<?php

declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use App\Security\LoginThrottle;
use App\Shared\Application\JobDispatcher;
use App\Shared\Infrastructure\Queue\PdoJobQueue;
use App\Shared\Infrastructure\Security\EncryptedPayload;
use App\Support\Application\OpenSupportTicket;
use App\Support\Application\SupportAccessService;
use App\Support\Infrastructure\PdoSupportAccessSessionRepository;
use App\Support\Infrastructure\PdoSupportTicketRepository;
use App\Support\Domain\SupportAccessAuditor;
use Config\Database;

function assertIntegration(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

$connection = (new Database())->connect();
$other = (new Database())->connect();
$cipher = EncryptedPayload::fromEnvironment();
$queue = new PdoJobQueue($connection);
$marker = bin2hex(random_bytes(6));

// --- Stacked queries bloqueadas pelo driver ----------------------------------
$stackedBlocked = false;
try {
    $connection->query('SELECT 1; SELECT 2');
} catch (PDOException) {
    $stackedBlocked = true;
}
assertIntegration($stackedBlocked, 'A conexão aceitou múltiplas instruções em uma chamada.');

// --- Fila: idempotência, falha permanente, recuperação e retry ---------------
$key = 'integration:' . $marker;
$firstId = $queue->enqueue('test.idempotent', $cipher->encrypt(['n' => 1]), 'integration-' . $marker, 3, $key);
$secondId = $queue->enqueue('test.idempotent', $cipher->encrypt(['n' => 2]), 'integration-' . $marker, 3, $key);
$staleId = $queue->enqueue('test.stale', $cipher->encrypt(['n' => 3]), 'integration-' . $marker, 3);
try {
    assertIntegration($firstId === $secondId, 'unique_key não impediu job duplicado.');

    $reserved = $queue->reserve('integration-' . $marker);
    $queue->fail((int) $reserved['id'], 'destinatário inválido');
    $row = $connection->query('SELECT status, failed_at FROM background_jobs WHERE id = ' . (int) $firstId)->fetch();
    assertIntegration($row['status'] === 'FAILED' && $row['failed_at'] !== null, 'fail() não marcou FAILED.');

    assertIntegration($queue->retryFailed($firstId) === 1, 'retryFailed() não devolveu o job.');
    $row = $connection->query('SELECT status, attempts FROM background_jobs WHERE id = ' . (int) $firstId)->fetch();
    assertIntegration($row['status'] === 'PENDING' && (int) $row['attempts'] === 0, 'Retry manual divergente.');

    // Simula worker que morreu com o job em PROCESSING há 20 minutos.
    $connection->exec(
        'UPDATE background_jobs SET status = "PROCESSING", attempts = 1,
         reserved_at = DATE_SUB(UTC_TIMESTAMP(6), INTERVAL 20 MINUTE) WHERE id = ' . (int) $staleId
    );
    assertIntegration($queue->recoverStale(600) >= 1, 'Job travado não foi recuperado.');
    $row = $connection->query('SELECT status FROM background_jobs WHERE id = ' . (int) $staleId)->fetch();
    assertIntegration($row['status'] === 'PENDING', 'Job recuperado deveria voltar para PENDING.');
    echo "Job queue reliability integration passed\n";
} finally {
    $delete = $connection->prepare('DELETE FROM background_jobs WHERE queue_name = :queue');
    $delete->execute(['queue' => 'integration-' . $marker]);
}

// --- Throttle de login ----------------------------------------------------------
$throttle = new LoginThrottle($connection, maxAttempts: 3, windowMinutes: 15, lockMinutes: 15);
$throttleKey = LoginThrottle::key('integration-' . $marker . '@example.test', '203.0.113.10');
try {
    $throttle->registerFailure($throttleKey);
    $throttle->registerFailure($throttleKey);
    assertIntegration($throttle->lockedForMinutes($throttleKey) === 0, 'Bloqueou antes do limite.');
    $throttle->registerFailure($throttleKey);
    assertIntegration($throttle->lockedForMinutes($throttleKey) > 0, 'Não bloqueou após o limite.');
    $throttle->clear($throttleKey);
    assertIntegration($throttle->lockedForMinutes($throttleKey) === 0, 'clear() não liberou o login.');
    echo "Login throttle integration passed\n";
} finally {
    $throttle->clear($throttleKey);
}

// --- Ticket + jobs na mesma transação -------------------------------------------
$tickets = new PdoSupportTicketRepository($connection);
$companyId = (int) ($connection->query('SELECT id FROM companies ORDER BY id LIMIT 1')->fetchColumn() ?: 0);
$userId = (int) ($connection->query('SELECT id_usuario FROM usuario ORDER BY id_usuario LIMIT 1')->fetchColumn() ?: 0);
assertIntegration($companyId > 0 && $userId > 0, 'Seed de integração sem empresa/usuário.');

$service = new OpenSupportTicket($tickets, JobDispatcher::fromConnection($connection), hourlyLimit: 100);
$ticket = $service->open([
    'user_id' => $userId,
    'company_id' => $companyId,
    'company_name' => 'Integração',
    'name' => 'Teste Integração',
    'email' => 'integration-' . $marker . '@example.test',
    'message' => 'Mensagem de teste de integração ' . $marker,
]);

try {
    assertIntegration($tickets->findByNumber($ticket['ticket_number']) !== null, 'Ticket não foi gravado.');
    $jobs = $connection->prepare('SELECT job_type FROM background_jobs WHERE unique_key LIKE :key ORDER BY id');
    $jobs->execute(['key' => 'support_ticket:%:' . $ticket['ticket_number']]);
    assertIntegration(
        $jobs->fetchAll(PDO::FETCH_COLUMN) === ['mail.support_ticket.team', 'mail.support_ticket.confirmation'],
        'Jobs do ticket não foram gravados.'
    );
    assertIntegration(
        $tickets->countCreatedByUserSince($userId, new DateTimeImmutable('-1 hour', new DateTimeZone('UTC'))) >= 1,
        'Contagem para rate limit não encontrou o ticket recém-criado (fuso horário?).'
    );

    // Rollback: se o insert do job falhar, o ticket também não fica.
    $countBefore = (int) $connection->query('SELECT COUNT(*) FROM support_tickets')->fetchColumn();
    try {
        $tickets->transactional(function () use ($tickets, $connection, $userId): void {
            $tickets->insert([
                'ticket_number' => 'TK-19990101-ROLLBK',
                'company_id' => null,
                'user_id' => $userId,
                'requester_name' => 'x',
                'requester_email' => 'x@example.test',
                'message' => 'rollback test',
                'ip_address' => null,
                'created_at' => gmdate('Y-m-d H:i:s'),
            ]);
            throw new RuntimeException('falha simulada ao enfileirar');
        });
    } catch (RuntimeException) {
    }
    assertIntegration(
        (int) $connection->query('SELECT COUNT(*) FROM support_tickets')->fetchColumn() === $countBefore,
        'Ticket permaneceu gravado após rollback.'
    );
    echo "Support ticket integration passed\n";

    // --- Sessão de suporte persistida ------------------------------------------
    $auditor = new class implements SupportAccessAuditor {
        public array $events = [];
        public function record(string $event, array $session, array $details = []): void
        {
            $this->events[] = $event;
        }
    };
    $access = new SupportAccessService(
        new PdoSupportAccessSessionRepository($connection),
        $tickets,
        $auditor,
        null,
        ttlMinutes: 30
    );
    $session = $access->start($userId, $companyId, 'Integração', 'Teste de integração do suporte', $ticket['ticket_number']);
    try {
        assertIntegration($access->activeSession((int) $session['id'], $userId, $companyId) !== null, 'Sessão recém-criada inválida.');

        $other->exec('UPDATE support_access_sessions SET expires_at = DATE_SUB(UTC_TIMESTAMP(6), INTERVAL 1 MINUTE) WHERE id = ' . (int) $session['id']);
        assertIntegration($access->activeSession((int) $session['id'], $userId, $companyId) === null, 'Sessão expirada no banco ainda vale.');
        $row = $connection->query('SELECT end_reason FROM support_access_sessions WHERE id = ' . (int) $session['id'])->fetch();
        assertIntegration($row['end_reason'] === 'EXPIRED', 'Expiração não foi persistida.');
        assertIntegration($auditor->events === ['IMPERSONATION_STARTED', 'IMPERSONATION_ENDED'], 'Eventos de auditoria divergentes.');
        echo "Support access session integration passed\n";
    } finally {
        $other->exec('DELETE FROM support_access_sessions WHERE id = ' . (int) $session['id']);
    }
} finally {
    $deleteJobs = $connection->prepare('DELETE FROM background_jobs WHERE unique_key LIKE :key');
    $deleteJobs->execute(['key' => 'support_ticket:%:' . $ticket['ticket_number']]);
    $deleteTicket = $connection->prepare('DELETE FROM support_tickets WHERE ticket_number = :number');
    $deleteTicket->execute(['number' => $ticket['ticket_number']]);
}

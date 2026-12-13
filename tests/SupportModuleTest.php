<?php

declare(strict_types=1);

require __DIR__ . '/../vendor/autoload.php';

use App\Shared\Application\JobDispatcher;
use App\Shared\Domain\JobQueue;
use App\Shared\Infrastructure\Security\EncryptedPayload;
use App\Support\Application\OpenSupportTicket;
use App\Support\Application\SupportAccessService;
use App\Support\Domain\SupportAccessAuditor;
use App\Support\Domain\SupportAccessSessionRepository;
use App\Support\Domain\SupportTicketRepository;
use App\Support\Domain\SupportValidationException;
use App\Support\Infrastructure\SupportTicketMailer;

final class SupportMemoryQueue implements JobQueue
{
    public array $jobs = [];
    public function enqueue(string $type, string $encryptedPayload, string $queue = 'default', int $maxAttempts = 5, ?string $uniqueKey = null): int
    {
        $this->jobs[] = compact('type', 'encryptedPayload', 'queue', 'maxAttempts', 'uniqueKey');

        return count($this->jobs);
    }
    public function reserve(string $queue = 'default'): ?array { return null; }
    public function complete(int $jobId): void {}
    public function release(int $jobId, string $error, int $delaySeconds): void {}
    public function fail(int $jobId, string $error): void {}
    public function recoverStale(int $timeoutSeconds): int { return 0; }
}

final class MemoryTicketRepository implements SupportTicketRepository
{
    public array $tickets = [];
    public int $transactions = 0;
    public function transactional(callable $callback): mixed { $this->transactions++; return $callback(); }
    public function insert(array $ticket): int { $this->tickets[] = $ticket; return count($this->tickets); }
    public function ticketNumberExists(string $ticketNumber): bool
    {
        return in_array($ticketNumber, array_column($this->tickets, 'ticket_number'), true);
    }
    public function countCreatedByUserSince(int $userId, DateTimeImmutable $since): int
    {
        return count(array_filter($this->tickets, static fn (array $t): bool => $t['user_id'] === $userId
            && new DateTimeImmutable($t['created_at'], new DateTimeZone('UTC')) >= $since));
    }
    public function recentByUser(int $userId, int $limit = 5): array { return []; }
    public function findByNumber(string $ticketNumber): ?array
    {
        foreach ($this->tickets as $ticket) {
            if ($ticket['ticket_number'] === $ticketNumber) {
                return $ticket;
            }
        }

        return null;
    }
}

final class MemorySupportSessions implements SupportAccessSessionRepository
{
    public array $rows = [];
    public array $admins = [];
    public function create(array $session): int
    {
        $id = count($this->rows) + 1;
        $this->rows[$id] = $session + ['id' => $id, 'ended_at' => null, 'end_reason' => null, 'last_seen_at' => null];

        return $id;
    }
    public function find(int $id): ?array { return $this->rows[$id] ?? null; }
    public function findOpenForAdmin(int $superAdminUserId): array
    {
        return array_values(array_filter($this->rows, static fn (array $row): bool =>
            $row['super_admin_user_id'] === $superAdminUserId && $row['ended_at'] === null));
    }
    public function end(int $id, string $endReason, DateTimeImmutable $endedAt): bool
    {
        if (!isset($this->rows[$id]) || $this->rows[$id]['ended_at'] !== null) {
            return false;
        }
        $this->rows[$id]['ended_at'] = $endedAt->format('Y-m-d H:i:s.u');
        $this->rows[$id]['end_reason'] = $endReason;

        return true;
    }
    public function touch(int $id, DateTimeImmutable $seenAt): void { $this->rows[$id]['last_seen_at'] = $seenAt->format('c'); }
    public function updateSimulatedRole(int $id, ?string $simulatedRole): void { $this->rows[$id]['simulated_role'] = $simulatedRole; }
    public function companyAdministrators(int $companyId): array { return $this->admins[$companyId] ?? []; }
}

final class MemoryAuditor implements SupportAccessAuditor
{
    public array $events = [];
    public function record(string $event, array $session, array $details = []): void
    {
        $this->events[] = ['event' => $event, 'session_id' => $session['id'] ?? null] + $details;
    }
}

function assertSupport(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

function expectValidationError(callable $callback, string $message): void
{
    try {
        $callback();
    } catch (SupportValidationException) {
        return;
    }

    throw new RuntimeException($message);
}

$cipher = new EncryptedPayload('test-job-queue-key-with-32-characters');

// ============================================================================
// Tickets de suporte
// ============================================================================
$queue = new SupportMemoryQueue();
$tickets = new MemoryTicketRepository();
$service = new OpenSupportTicket($tickets, new JobDispatcher($queue, $cipher), hourlyLimit: 2);
$request = [
    'user_id' => 7,
    'company_id' => 3,
    'company_name' => 'SafePark',
    'name' => 'Maria <b>Silva</b>',
    'email' => 'Maria@Example.test',
    'message' => "Não consigo emitir o relatório mensal.\nAparece erro 500.",
    'ip_address' => '10.0.0.1',
];

$ticket = $service->open($request);
assertSupport(preg_match('/^TK-\d{8}-[A-Z2-9]{6}$/', $ticket['ticket_number']) === 1, 'Formato do ticket inválido.');
assertSupport($tickets->transactions === 1, 'Ticket e jobs devem ser gravados na mesma transação.');
assertSupport($tickets->tickets[0]['requester_name'] === 'Maria Silva', 'Nome do solicitante não foi sanitizado.');
assertSupport($tickets->tickets[0]['requester_email'] === 'maria@example.test', 'E-mail não foi normalizado.');
assertSupport(count($queue->jobs) === 2, 'Ticket deve gerar aviso à equipe e confirmação ao solicitante.');
assertSupport(
    $queue->jobs[0]['type'] === OpenSupportTicket::JOB_TEAM_NOTIFICATION
        && $queue->jobs[1]['type'] === OpenSupportTicket::JOB_REQUESTER_CONFIRMATION
        && $queue->jobs[0]['queue'] === 'mail',
    'Jobs do ticket divergentes.'
);
assertSupport(
    $queue->jobs[0]['uniqueKey'] === 'support_ticket:team:' . $ticket['ticket_number'],
    'Job do ticket sem chave de idempotência.'
);
$payload = $cipher->decrypt($queue->jobs[0]['encryptedPayload']);
assertSupport($payload['ticket_number'] === $ticket['ticket_number'], 'Payload do ticket divergente.');
assertSupport(!str_contains($queue->jobs[0]['encryptedPayload'], 'relatório'), 'Payload do ticket não foi cifrado.');

expectValidationError(fn () => $service->open(['email' => 'invalido'] + $request), 'E-mail inválido foi aceito.');
expectValidationError(fn () => $service->open(['message' => 'curto'] + $request), 'Mensagem curta foi aceita.');
expectValidationError(fn () => $service->open(['name' => '<i></i>'] + $request), 'Nome vazio foi aceito.');

$service->open($request);
expectValidationError(fn () => $service->open($request), 'Limite de tickets por hora não foi aplicado.');
$service->open(['user_id' => 8] + $request);

// E-mail do ticket escapa todo conteúdo do usuário.
$html = (new ReflectionMethod(SupportTicketMailer::class, 'html'))->invoke(new SupportTicketMailer(), [
    'ticket_number' => 'TK-20261213-ABC234',
    'requester_name' => '<script>alert(1)</script>',
    'requester_email' => 'x@example.test',
    'company_name' => '<img src=x onerror=alert(1)>',
    'message' => "linha 1\n<iframe src=//evil>",
    'opened_at' => '13/12/2026 10:00',
], 'Novo ticket', 'Intro');
assertSupport(
    !str_contains($html, '<script>') && !str_contains($html, '<img src=x') && !str_contains($html, '<iframe'),
    'Template do ticket aceitou HTML do usuário.'
);

// ============================================================================
// Acesso de suporte (Super-Admin no ambiente do cliente)
// ============================================================================
$now = new DateTimeImmutable('2026-12-13 12:00:00', new DateTimeZone('UTC'));
$clock = function () use (&$now): DateTimeImmutable {
    return $now;
};
$sessions = new MemorySupportSessions();
$sessions->admins[3] = [['email' => 'admin@safepark.test', 'name' => 'Admin SafePark']];
$auditor = new MemoryAuditor();
$noticeQueue = new SupportMemoryQueue();
$access = new SupportAccessService(
    $sessions,
    $tickets,
    $auditor,
    new JobDispatcher($noticeQueue, $cipher),
    ttlMinutes: 30,
    notifyTenant: true,
    clock: $clock
);

expectValidationError(fn () => $access->start(1, 3, 'SafePark', 'curto'), 'Acesso sem motivo foi aceito.');
expectValidationError(
    fn () => $access->start(1, 3, 'SafePark', 'Investigar erro no relatório', 'TK-0000'),
    'Ticket em formato inválido foi aceito.'
);
expectValidationError(
    fn () => $access->start(1, 3, 'SafePark', 'Investigar erro no relatório', 'TK-20261213-ZZZZZZ'),
    'Ticket inexistente foi aceito.'
);
expectValidationError(
    fn () => $access->start(1, 99, 'Outra', 'Investigar erro no relatório', $ticket['ticket_number']),
    'Ticket de outra empresa foi aceito.'
);
assertSupport($sessions->rows === [], 'Tentativas inválidas não podem abrir sessão.');

$first = $access->start(1, 3, 'SafePark', 'Investigar erro no relatório', strtolower($ticket['ticket_number']), '10.0.0.9', 'Firefox');
assertSupport($first['ticket_number'] === $ticket['ticket_number'], 'Ticket não foi normalizado/vinculado.');
assertSupport($first['expires_at'] === '2026-12-13 12:30:00.000000', 'Prazo do acesso divergente.');
assertSupport($auditor->events[0]['event'] === 'IMPERSONATION_STARTED'
    && $auditor->events[0]['reason'] === 'Investigar erro no relatório', 'Início do suporte não foi auditado com motivo.');
assertSupport(
    count($noticeQueue->jobs) === 1 && $noticeQueue->jobs[0]['type'] === SupportAccessService::JOB_TENANT_NOTICE,
    'Administrador da empresa não foi avisado do acesso.'
);

// Sessão válida dentro do prazo; inválida para outro usuário/empresa.
$now = $now->modify('+10 minutes');
assertSupport($access->activeSession((int) $first['id'], 1, 3) !== null, 'Sessão válida foi rejeitada.');
assertSupport($access->activeSession((int) $first['id'], 2, 3) === null, 'Sessão aceita para outro usuário.');
assertSupport($access->activeSession((int) $first['id'], 1, 4) === null, 'Sessão aceita para outra empresa.');
assertSupport($access->activeSession(null, 1, 3) === null, 'Sessão sem id foi aceita.');
assertSupport($access->minutesRemaining($first) === 20, 'Minutos restantes divergentes.');

// Nova sessão substitui a anterior.
$second = $access->start(1, 3, 'SafePark', 'Acompanhar fechamento de caixa');
assertSupport($sessions->rows[(int) $first['id']]['end_reason'] === 'REPLACED', 'Sessão anterior não foi encerrada.');
assertSupport($access->activeSession((int) $first['id'], 1, 3) === null, 'Sessão substituída ainda autoriza acesso.');

// Expiração: encerra e audita na próxima requisição.
$now = $now->modify('+31 minutes');
assertSupport($access->activeSession((int) $second['id'], 1, 3) === null, 'Sessão expirada ainda autoriza acesso.');
assertSupport($sessions->rows[(int) $second['id']]['end_reason'] === 'EXPIRED', 'Expiração não foi registrada.');
$lastEvent = end($auditor->events);
assertSupport($lastEvent['event'] === 'IMPERSONATION_ENDED' && $lastEvent['end_reason'] === 'EXPIRED', 'Expiração não foi auditada.');

// Encerramento manual só pelo dono e só uma vez.
$third = $access->start(1, 3, 'SafePark', 'Revisar permissões do operador');
assertSupport(!$access->end((int) $third['id'], 2), 'Outro usuário encerrou a sessão de suporte.');
assertSupport($access->end((int) $third['id'], 1), 'Encerramento manual falhou.');
assertSupport(!$access->end((int) $third['id'], 1), 'Sessão foi encerrada duas vezes.');

echo "Support module test passed\n";

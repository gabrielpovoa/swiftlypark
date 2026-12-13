<?php

declare(strict_types=1);

namespace App\Support\Application;

use App\Security\InputSanitizer;
use App\Shared\Application\JobDispatcher;
use App\Support\Domain\SupportAccessAuditor;
use App\Support\Domain\SupportAccessSessionRepository;
use App\Support\Domain\SupportTicketRepository;
use App\Support\Domain\SupportValidationException;
use App\Support\Infrastructure\AuditLogSupportAccessAuditor;
use App\Support\Infrastructure\PdoSupportAccessSessionRepository;
use App\Support\Infrastructure\PdoSupportTicketRepository;
use App\Repositories\AuditLogRepository;
use DateTimeImmutable;
use DateTimeZone;
use PDO;

/**
 * Regras do acesso de suporte (Super-Admin atuando no ambiente de um cliente).
 *
 * - Todo acesso exige motivo; o número de ticket é opcional, mas, se
 *   informado, precisa existir e pertencer à empresa acessada.
 * - O acesso expira (SUPPORT_ACCESS_TTL_MINUTES, padrão 60) e vale no banco:
 *   a cada requisição a sessão é revalidada; expirada, é encerrada e auditada.
 * - Só existe uma sessão aberta por Super-Admin: iniciar outra encerra a
 *   anterior (REPLACED).
 * - Opcionalmente (SUPPORT_ACCESS_NOTIFY_TENANT=true) os administradores da
 *   empresa recebem um e-mail avisando do acesso, via fila.
 */
final class SupportAccessService
{
    public const END_MANUAL = 'MANUAL';
    public const END_EXPIRED = 'EXPIRED';
    public const END_REPLACED = 'REPLACED';
    public const END_LOGOUT = 'LOGOUT';
    public const END_REVOKED = 'REVOKED';

    public const JOB_TENANT_NOTICE = 'mail.support_access.notice';

    private const MIN_REASON_LENGTH = 10;
    private const MAX_REASON_LENGTH = 500;
    private const TICKET_PATTERN = '/^TK-\d{8}-[A-Z0-9]{6}$/';

    /** @var callable(): DateTimeImmutable */
    private $clock;

    public function __construct(
        private readonly SupportAccessSessionRepository $sessions,
        private readonly SupportTicketRepository $tickets,
        private readonly SupportAccessAuditor $auditor,
        private readonly ?JobDispatcher $jobs = null,
        private readonly int $ttlMinutes = 60,
        private readonly bool $notifyTenant = false,
        ?callable $clock = null
    ) {
        $this->clock = $clock ?? static fn (): DateTimeImmutable => new DateTimeImmutable('now', new DateTimeZone('UTC'));
    }

    public static function fromConnection(PDO $connection, array $actor = []): self
    {
        return new self(
            new PdoSupportAccessSessionRepository($connection),
            new PdoSupportTicketRepository($connection),
            new AuditLogSupportAccessAuditor(new AuditLogRepository($connection), $actor),
            JobDispatcher::fromConnection($connection),
            self::ttlFromEnvironment(),
            filter_var(getenv('SUPPORT_ACCESS_NOTIFY_TENANT') ?: false, FILTER_VALIDATE_BOOL)
        );
    }

    public static function ttlFromEnvironment(): int
    {
        return max(5, min(480, (int) (getenv('SUPPORT_ACCESS_TTL_MINUTES') ?: 60)));
    }

    /**
     * @return array<string, mixed> a sessão criada (inclui id e expires_at)
     */
    public function start(
        int $superAdminUserId,
        int $companyId,
        string $companyName,
        mixed $reason,
        mixed $ticketNumber = null,
        ?string $ipAddress = null,
        ?string $userAgent = null
    ): array {
        $reason = (new InputSanitizer())->text($reason, self::MAX_REASON_LENGTH);
        if (mb_strlen($reason) < self::MIN_REASON_LENGTH) {
            throw new SupportValidationException(sprintf(
                'Informe o motivo do acesso de suporte (mínimo de %d caracteres).',
                self::MIN_REASON_LENGTH
            ));
        }

        $ticketNumber = $this->normalizeTicket($ticketNumber, $companyId);
        $now = $this->now();

        foreach ($this->sessions->findOpenForAdmin($superAdminUserId) as $open) {
            $this->endSession($open, self::END_REPLACED, $now);
        }

        $session = [
            'super_admin_user_id' => $superAdminUserId,
            'company_id' => $companyId,
            'company_name' => $companyName,
            'reason' => $reason,
            'ticket_number' => $ticketNumber,
            'simulated_role' => null,
            'ip_address' => $ipAddress !== null ? mb_substr($ipAddress, 0, 45) : null,
            'user_agent' => $userAgent !== null ? mb_substr($userAgent, 0, 255) : null,
            'started_at' => $now->format('Y-m-d H:i:s.u'),
            'expires_at' => $now->modify(sprintf('+%d minutes', $this->ttlMinutes))->format('Y-m-d H:i:s.u'),
        ];
        $session['id'] = $this->sessions->create($session);

        $this->auditor->record('IMPERSONATION_STARTED', $session, [
            'reason' => $reason,
            'ticket_number' => $ticketNumber,
            'expires_at' => $session['expires_at'],
            'ttl_minutes' => $this->ttlMinutes,
        ]);

        $this->notifyTenantAdministrators($session);

        return $session;
    }

    /**
     * Revalida a sessão de suporte de uma requisição.
     *
     * @return array<string, mixed>|null a sessão ativa, ou null se não vale mais
     *                                   (inexistente, de outro usuário/empresa,
     *                                   encerrada ou expirada — esta é encerrada aqui).
     */
    public function activeSession(?int $sessionId, int $superAdminUserId, int $companyId): ?array
    {
        if ($sessionId === null || $sessionId < 1) {
            return null;
        }

        $session = $this->sessions->find($sessionId);
        if ($session === null
            || (int) $session['super_admin_user_id'] !== $superAdminUserId
            || (int) $session['company_id'] !== $companyId
            || $session['ended_at'] !== null
        ) {
            return null;
        }

        $now = $this->now();
        if ($this->expiresAt($session) <= $now) {
            $this->endSession($session, self::END_EXPIRED, $now);

            return null;
        }

        $this->sessions->touch($sessionId, $now);

        return $session;
    }

    public function changeSimulatedRole(int $sessionId, ?string $roleSlug): void
    {
        $this->sessions->updateSimulatedRole($sessionId, $roleSlug);
    }

    public function end(int $sessionId, int $superAdminUserId, string $endReason = self::END_MANUAL): bool
    {
        $session = $this->sessions->find($sessionId);
        if ($session === null
            || (int) $session['super_admin_user_id'] !== $superAdminUserId
            || $session['ended_at'] !== null
        ) {
            return false;
        }

        return $this->endSession($session, $endReason, $this->now());
    }

    public function minutesRemaining(array $session): int
    {
        $seconds = $this->expiresAt($session)->getTimestamp() - $this->now()->getTimestamp();

        return max(0, (int) ceil($seconds / 60));
    }

    /** @param array<string, mixed> $session */
    private function endSession(array $session, string $endReason, DateTimeImmutable $now): bool
    {
        if (!$this->sessions->end((int) $session['id'], $endReason, $now)) {
            return false;
        }

        $this->auditor->record('IMPERSONATION_ENDED', $session, [
            'end_reason' => $endReason,
            'duration_minutes' => (int) max(
                0,
                round(($now->getTimestamp() - $this->parse((string) $session['started_at'])->getTimestamp()) / 60)
            ),
        ]);

        return true;
    }

    private function normalizeTicket(mixed $ticketNumber, int $companyId): ?string
    {
        $ticketNumber = strtoupper(trim((string) $ticketNumber));
        if ($ticketNumber === '') {
            return null;
        }

        if (preg_match(self::TICKET_PATTERN, $ticketNumber) !== 1) {
            throw new SupportValidationException('Número de ticket inválido. Use o formato TK-AAAAMMDD-XXXXXX.');
        }

        $ticket = $this->tickets->findByNumber($ticketNumber);
        if ($ticket === null) {
            throw new SupportValidationException('Ticket de suporte não encontrado.');
        }

        if ($ticket['company_id'] !== null && (int) $ticket['company_id'] !== $companyId) {
            throw new SupportValidationException('Este ticket foi aberto por outra empresa.');
        }

        return $ticketNumber;
    }

    /** @param array<string, mixed> $session */
    private function notifyTenantAdministrators(array $session): void
    {
        if (!$this->notifyTenant || $this->jobs === null) {
            return;
        }

        foreach ($this->sessions->companyAdministrators((int) $session['company_id']) as $admin) {
            $this->jobs->dispatch(
                self::JOB_TENANT_NOTICE,
                [
                    'recipient_email' => $admin['email'],
                    'recipient_name' => $admin['name'],
                    'company_name' => $session['company_name'],
                    'reason' => $session['reason'],
                    'ticket_number' => $session['ticket_number'],
                    'started_at' => $this->parse((string) $session['started_at'])
                        ->setTimezone(new DateTimeZone('America/Sao_Paulo'))->format('d/m/Y H:i'),
                    'expires_at' => $this->parse((string) $session['expires_at'])
                        ->setTimezone(new DateTimeZone('America/Sao_Paulo'))->format('d/m/Y H:i'),
                ],
                JobDispatcher::QUEUE_MAIL,
                5,
                sprintf('support_access:%d:%s', (int) $session['id'], hash('sha256', strtolower($admin['email'])))
            );
        }
    }

    /** @param array<string, mixed> $session */
    private function expiresAt(array $session): DateTimeImmutable
    {
        return $this->parse((string) $session['expires_at']);
    }

    private function parse(string $value): DateTimeImmutable
    {
        return new DateTimeImmutable($value, new DateTimeZone('UTC'));
    }

    private function now(): DateTimeImmutable
    {
        return ($this->clock)();
    }
}

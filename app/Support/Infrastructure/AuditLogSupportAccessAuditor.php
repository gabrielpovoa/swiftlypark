<?php

declare(strict_types=1);

namespace App\Support\Infrastructure;

use App\Repositories\AuditLogRepository;
use App\Support\Domain\SupportAccessAuditor;
use DateTimeImmutable;
use DateTimeZone;

/**
 * Grava os eventos do modo suporte em audit_logs.
 *
 * Funciona mesmo antes de o IdentityContext existir (ex.: expiração detectada
 * no início da requisição): o ator é informado explicitamente.
 */
final class AuditLogSupportAccessAuditor implements SupportAccessAuditor
{
    /**
     * @param array{email?: string|null, ip_address?: string|null, request_id?: string|null} $actor
     */
    public function __construct(
        private readonly AuditLogRepository $auditLogs,
        private readonly array $actor = []
    ) {
    }

    public function record(string $event, array $session, array $details = []): void
    {
        $now = new DateTimeImmutable('now', new DateTimeZone('UTC'));

        $this->auditLogs->insert([
            'user_id' => (int) $session['super_admin_user_id'],
            'company_id' => (int) $session['company_id'],
            'actor_email' => (string) ($this->actor['email'] ?? $_SESSION['user_email'] ?? 'desconhecido'),
            'action' => 'UPDATE',
            'entity' => 'support_impersonation',
            'entity_id' => (string) $session['company_id'],
            'old_values' => null,
            'new_values' => json_encode(array_merge([
                'event' => $event,
                'support_access_session_id' => (int) ($session['id'] ?? 0),
                'super_admin_user_id' => (int) $session['super_admin_user_id'],
                'target_company_id' => (int) $session['company_id'],
                'target_company_name' => (string) ($session['company_name'] ?? ''),
                'simulated_role' => $session['simulated_role'] ?? null,
            ], $details), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
            'ip_address' => (string) ($this->actor['ip_address'] ?? $_SERVER['REMOTE_ADDR'] ?? '0.0.0.0'),
            'request_id' => (string) ($this->actor['request_id'] ?? bin2hex(random_bytes(16))),
            'created_at' => $now->format('Y-m-d H:i:s.u'),
        ]);
    }
}

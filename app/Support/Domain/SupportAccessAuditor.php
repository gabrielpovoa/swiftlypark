<?php

declare(strict_types=1);

namespace App\Support\Domain;

/**
 * Registra eventos do modo suporte na trilha de auditoria.
 */
interface SupportAccessAuditor
{
    /**
     * @param array<string, mixed> $session linha de support_access_sessions
     * @param array<string, mixed> $details campos extras do evento
     */
    public function record(string $event, array $session, array $details = []): void;
}

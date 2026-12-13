<?php

declare(strict_types=1);

namespace App\Support\Domain;

use DateTimeImmutable;

interface SupportAccessSessionRepository
{
    /** @param array<string, mixed> $session */
    public function create(array $session): int;

    /** @return array<string, mixed>|null */
    public function find(int $id): ?array;

    /** @return list<array<string, mixed>> sessões ainda abertas do Super-Admin */
    public function findOpenForAdmin(int $superAdminUserId): array;

    /** Encerra a sessão se ainda estiver aberta. Retorna true se encerrou agora. */
    public function end(int $id, string $endReason, DateTimeImmutable $endedAt): bool;

    public function touch(int $id, DateTimeImmutable $seenAt): void;

    public function updateSimulatedRole(int $id, ?string $simulatedRole): void;

    /** @return list<array{email: string, name: string}> administradores ativos da empresa */
    public function companyAdministrators(int $companyId): array;
}

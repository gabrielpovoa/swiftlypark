<?php

declare(strict_types=1);

namespace App\Support\Domain;

interface SupportTicketRepository
{
    /**
     * Executa $callback em uma transação. Jobs despachados com a mesma
     * conexão dentro do callback só são gravados se o ticket também for.
     *
     * @template T
     * @param callable(): T $callback
     * @return T
     */
    public function transactional(callable $callback): mixed;

    /** @param array<string, mixed> $ticket */
    public function insert(array $ticket): int;

    public function ticketNumberExists(string $ticketNumber): bool;

    public function countCreatedByUserSince(int $userId, \DateTimeImmutable $since): int;

    /** @return list<array<string, mixed>> */
    public function recentByUser(int $userId, int $limit = 5): array;

    /** @return array<string, mixed>|null */
    public function findByNumber(string $ticketNumber): ?array;
}

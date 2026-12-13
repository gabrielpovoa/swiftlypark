<?php

declare(strict_types=1);

namespace App\Support\Infrastructure;

use App\Support\Domain\SupportTicketRepository;
use DateTimeImmutable;
use PDO;
use Throwable;

final class PdoSupportTicketRepository implements SupportTicketRepository
{
    public function __construct(private readonly PDO $connection)
    {
    }

    public function transactional(callable $callback): mixed
    {
        $this->connection->beginTransaction();

        try {
            $result = $callback();
            $this->connection->commit();

            return $result;
        } catch (Throwable $throwable) {
            if ($this->connection->inTransaction()) {
                $this->connection->rollBack();
            }

            throw $throwable;
        }
    }

    public function insert(array $ticket): int
    {
        $statement = $this->connection->prepare(
            'INSERT INTO support_tickets
                (ticket_number, company_id, user_id, requester_name, requester_email, message, ip_address, created_at)
             VALUES
                (:ticket_number, :company_id, :user_id, :requester_name, :requester_email, :message, :ip_address, :created_at)'
        );
        $statement->execute([
            'ticket_number' => $ticket['ticket_number'],
            'company_id' => $ticket['company_id'],
            'user_id' => $ticket['user_id'],
            'requester_name' => $ticket['requester_name'],
            'requester_email' => $ticket['requester_email'],
            'message' => $ticket['message'],
            'ip_address' => $ticket['ip_address'],
            'created_at' => $ticket['created_at'],
        ]);

        return (int) $this->connection->lastInsertId();
    }

    public function ticketNumberExists(string $ticketNumber): bool
    {
        $statement = $this->connection->prepare(
            'SELECT 1 FROM support_tickets WHERE ticket_number = :ticket_number LIMIT 1'
        );
        $statement->execute(['ticket_number' => $ticketNumber]);

        return $statement->fetchColumn() !== false;
    }

    public function countCreatedByUserSince(int $userId, DateTimeImmutable $since): int
    {
        $statement = $this->connection->prepare(
            'SELECT COUNT(*) FROM support_tickets WHERE user_id = :user_id AND created_at >= :since'
        );
        $statement->execute([
            'user_id' => $userId,
            'since' => $since->format('Y-m-d H:i:s.u'),
        ]);

        return (int) $statement->fetchColumn();
    }

    public function recentByUser(int $userId, int $limit = 5): array
    {
        $statement = $this->connection->prepare(
            'SELECT ticket_number, status, created_at, LEFT(message, 140) AS excerpt
             FROM support_tickets WHERE user_id = :user_id
             ORDER BY created_at DESC, id DESC LIMIT :limit'
        );
        $statement->bindValue(':user_id', $userId, PDO::PARAM_INT);
        $statement->bindValue(':limit', max(1, min($limit, 50)), PDO::PARAM_INT);
        $statement->execute();

        return $statement->fetchAll(PDO::FETCH_ASSOC);
    }

    public function findByNumber(string $ticketNumber): ?array
    {
        $statement = $this->connection->prepare(
            'SELECT id, ticket_number, company_id, user_id, status, created_at
             FROM support_tickets WHERE ticket_number = :ticket_number LIMIT 1'
        );
        $statement->execute(['ticket_number' => $ticketNumber]);
        $ticket = $statement->fetch(PDO::FETCH_ASSOC);

        return $ticket === false ? null : $ticket;
    }
}

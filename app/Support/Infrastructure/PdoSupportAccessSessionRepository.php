<?php

declare(strict_types=1);

namespace App\Support\Infrastructure;

use App\Support\Domain\SupportAccessSessionRepository;
use DateTimeImmutable;
use PDO;

final class PdoSupportAccessSessionRepository implements SupportAccessSessionRepository
{
    public function __construct(private readonly PDO $connection)
    {
    }

    public function create(array $session): int
    {
        $statement = $this->connection->prepare(
            'INSERT INTO support_access_sessions
                (super_admin_user_id, company_id, reason, ticket_number, simulated_role,
                 ip_address, user_agent, started_at, expires_at, last_seen_at)
             VALUES
                (:super_admin_user_id, :company_id, :reason, :ticket_number, :simulated_role,
                 :ip_address, :user_agent, :started_at, :expires_at, :last_seen_at)'
        );
        $statement->execute([
            'super_admin_user_id' => $session['super_admin_user_id'],
            'company_id' => $session['company_id'],
            'reason' => $session['reason'],
            'ticket_number' => $session['ticket_number'],
            'simulated_role' => $session['simulated_role'],
            'ip_address' => $session['ip_address'],
            'user_agent' => $session['user_agent'],
            'started_at' => $session['started_at'],
            'expires_at' => $session['expires_at'],
            'last_seen_at' => $session['started_at'],
        ]);

        return (int) $this->connection->lastInsertId();
    }

    public function find(int $id): ?array
    {
        $statement = $this->connection->prepare(
            'SELECT s.*, c.name AS company_name
             FROM support_access_sessions s
             LEFT JOIN companies c ON c.id = s.company_id
             WHERE s.id = :id LIMIT 1'
        );
        $statement->execute(['id' => $id]);
        $session = $statement->fetch(PDO::FETCH_ASSOC);

        return $session === false ? null : $session;
    }

    public function findOpenForAdmin(int $superAdminUserId): array
    {
        $statement = $this->connection->prepare(
            'SELECT s.*, c.name AS company_name
             FROM support_access_sessions s
             LEFT JOIN companies c ON c.id = s.company_id
             WHERE s.super_admin_user_id = :user_id AND s.ended_at IS NULL
             ORDER BY s.id'
        );
        $statement->execute(['user_id' => $superAdminUserId]);

        return $statement->fetchAll(PDO::FETCH_ASSOC);
    }

    public function end(int $id, string $endReason, DateTimeImmutable $endedAt): bool
    {
        $statement = $this->connection->prepare(
            'UPDATE support_access_sessions
             SET ended_at = :ended_at, end_reason = :end_reason
             WHERE id = :id AND ended_at IS NULL'
        );
        $statement->execute([
            'ended_at' => $endedAt->format('Y-m-d H:i:s.u'),
            'end_reason' => $endReason,
            'id' => $id,
        ]);

        return $statement->rowCount() === 1;
    }

    public function touch(int $id, DateTimeImmutable $seenAt): void
    {
        $statement = $this->connection->prepare(
            'UPDATE support_access_sessions SET last_seen_at = :seen_at WHERE id = :id AND ended_at IS NULL'
        );
        $statement->execute(['seen_at' => $seenAt->format('Y-m-d H:i:s.u'), 'id' => $id]);
    }

    public function updateSimulatedRole(int $id, ?string $simulatedRole): void
    {
        $statement = $this->connection->prepare(
            'UPDATE support_access_sessions SET simulated_role = :simulated_role WHERE id = :id AND ended_at IS NULL'
        );
        $statement->execute(['simulated_role' => $simulatedRole, 'id' => $id]);
    }

    public function companyAdministrators(int $companyId): array
    {
        $statement = $this->connection->prepare(
            'SELECT DISTINCT u.email, u.nome AS name
             FROM company_user cu
             INNER JOIN roles r ON r.id = cu.role_id
             INNER JOIN usuario u ON u.id_usuario = cu.user_id
             WHERE cu.company_id = :company_id
               AND r.slug = :role_slug
               AND u.deleted_at IS NULL'
        );
        $statement->execute(['company_id' => $companyId, 'role_slug' => 'admin']);

        return array_map(
            static fn (array $row): array => ['email' => (string) $row['email'], 'name' => (string) $row['name']],
            $statement->fetchAll(PDO::FETCH_ASSOC)
        );
    }
}

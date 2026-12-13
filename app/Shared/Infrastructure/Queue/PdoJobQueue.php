<?php

declare(strict_types=1);

namespace App\Shared\Infrastructure\Queue;

use App\Shared\Domain\JobQueue;
use PDO;
use Throwable;

final class PdoJobQueue implements JobQueue
{
    public function __construct(private readonly PDO $connection)
    {
    }

    public function enqueue(
        string $type,
        string $encryptedPayload,
        string $queue = 'default',
        int $maxAttempts = 5,
        ?string $uniqueKey = null
    ): int {
        // LAST_INSERT_ID(id) faz o MySQL devolver o id do job já existente
        // quando a chave de idempotência se repete.
        $statement = $this->connection->prepare(
            'INSERT INTO background_jobs (queue_name, job_type, unique_key, encrypted_payload, max_attempts)
             VALUES (:queue, :type, :unique_key, :payload, :max_attempts)
             ON DUPLICATE KEY UPDATE id = LAST_INSERT_ID(id)'
        );
        $statement->execute([
            'queue' => $queue,
            'type' => $type,
            'unique_key' => $uniqueKey !== null ? mb_substr($uniqueKey, 0, 191) : null,
            'payload' => $encryptedPayload,
            'max_attempts' => max(1, min($maxAttempts, 20)),
        ]);

        return (int) $this->connection->lastInsertId();
    }

    public function reserve(string $queue = 'default'): ?array
    {
        $this->connection->beginTransaction();
        try {
            $statement = $this->connection->prepare(
                'SELECT * FROM background_jobs WHERE queue_name = :queue AND status = "PENDING"
                 AND available_at <= UTC_TIMESTAMP(6) ORDER BY id LIMIT 1 FOR UPDATE SKIP LOCKED'
            );
            $statement->execute(['queue' => $queue]);
            $job = $statement->fetch(PDO::FETCH_ASSOC);
            if ($job === false) {
                $this->connection->commit();

                return null;
            }

            $update = $this->connection->prepare(
                'UPDATE background_jobs SET status = "PROCESSING", attempts = attempts + 1,
                 reserved_at = UTC_TIMESTAMP(6) WHERE id = :id AND status = "PENDING"'
            );
            $update->execute(['id' => $job['id']]);
            $this->connection->commit();
            $job['attempts'] = (int) $job['attempts'] + 1;

            return $job;
        } catch (Throwable $throwable) {
            if ($this->connection->inTransaction()) {
                $this->connection->rollBack();
            }

            throw $throwable;
        }
    }

    public function complete(int $jobId): void
    {
        // O payload cifrado é apagado ao concluir: dados sensíveis (OTP,
        // senha temporária) não permanecem no banco.
        $statement = $this->connection->prepare(
            'UPDATE background_jobs SET status = "COMPLETED", completed_at = UTC_TIMESTAMP(6),
             encrypted_payload = "", last_error = NULL WHERE id = :id AND status = "PROCESSING"'
        );
        $statement->execute(['id' => $jobId]);
    }

    public function release(int $jobId, string $error, int $delaySeconds): void
    {
        $statement = $this->connection->prepare(
            'UPDATE background_jobs
             SET failed_at = CASE WHEN attempts >= max_attempts THEN UTC_TIMESTAMP(6) ELSE NULL END,
                 status = CASE WHEN attempts >= max_attempts THEN "FAILED" ELSE "PENDING" END,
                 available_at = DATE_ADD(UTC_TIMESTAMP(6), INTERVAL :delay SECOND), reserved_at = NULL,
                 last_error = :error
             WHERE id = :id AND status = "PROCESSING"'
        );
        $statement->bindValue(':delay', max(1, min($delaySeconds, 86400)), PDO::PARAM_INT);
        $statement->bindValue(':error', self::sanitizeError($error));
        $statement->bindValue(':id', $jobId, PDO::PARAM_INT);
        $statement->execute();
    }

    public function fail(int $jobId, string $error): void
    {
        $statement = $this->connection->prepare(
            'UPDATE background_jobs
             SET status = "FAILED", failed_at = UTC_TIMESTAMP(6), reserved_at = NULL, last_error = :error
             WHERE id = :id AND status = "PROCESSING"'
        );
        $statement->bindValue(':error', self::sanitizeError($error));
        $statement->bindValue(':id', $jobId, PDO::PARAM_INT);
        $statement->execute();
    }

    public function recoverStale(int $timeoutSeconds): int
    {
        $statement = $this->connection->prepare(
            'UPDATE background_jobs
             SET failed_at = CASE WHEN attempts >= max_attempts THEN UTC_TIMESTAMP(6) ELSE NULL END,
                 status = CASE WHEN attempts >= max_attempts THEN "FAILED" ELSE "PENDING" END,
                 available_at = UTC_TIMESTAMP(6), reserved_at = NULL,
                 last_error = "Worker interrompido durante o processamento; job recuperado."
             WHERE status = "PROCESSING"
               AND reserved_at < DATE_SUB(UTC_TIMESTAMP(6), INTERVAL :timeout SECOND)'
        );
        $statement->bindValue(':timeout', max(30, $timeoutSeconds), PDO::PARAM_INT);
        $statement->execute();

        return $statement->rowCount();
    }

    /**
     * Contagem por fila e status, para monitoramento (cli/jobs.php stats).
     *
     * @return list<array{queue_name: string, status: string, total: int}>
     */
    public function stats(): array
    {
        $statement = $this->connection->query(
            'SELECT queue_name, status, COUNT(*) AS total
             FROM background_jobs GROUP BY queue_name, status ORDER BY queue_name, status'
        );

        return array_map(
            static fn (array $row): array => [
                'queue_name' => (string) $row['queue_name'],
                'status' => (string) $row['status'],
                'total' => (int) $row['total'],
            ],
            $statement->fetchAll(PDO::FETCH_ASSOC)
        );
    }

    /** @return list<array<string, mixed>> */
    public function failedJobs(int $limit = 20): array
    {
        $statement = $this->connection->prepare(
            'SELECT id, queue_name, job_type, attempts, max_attempts, last_error, failed_at, created_at
             FROM background_jobs WHERE status = "FAILED" ORDER BY id DESC LIMIT :limit'
        );
        $statement->bindValue(':limit', max(1, min($limit, 500)), PDO::PARAM_INT);
        $statement->execute();

        return $statement->fetchAll(PDO::FETCH_ASSOC);
    }

    /**
     * Devolve jobs FAILED para a fila com novas tentativas.
     * Sem $jobId, reprocessa todos os que ainda têm payload.
     */
    public function retryFailed(?int $jobId = null): int
    {
        $sql = 'UPDATE background_jobs
                SET status = "PENDING", attempts = 0, available_at = UTC_TIMESTAMP(6),
                    reserved_at = NULL, failed_at = NULL
                WHERE status = "FAILED" AND encrypted_payload <> ""';
        $parameters = [];

        if ($jobId !== null) {
            $sql .= ' AND id = :id';
            $parameters['id'] = $jobId;
        }

        $statement = $this->connection->prepare($sql);
        $statement->execute($parameters);

        return $statement->rowCount();
    }

    /**
     * Remove jobs concluídos (e falhos, se pedido) mais antigos que $days dias.
     */
    public function purge(int $days, bool $includeFailed = false): int
    {
        $statuses = $includeFailed ? '"COMPLETED", "FAILED"' : '"COMPLETED"';
        $statement = $this->connection->prepare(
            'DELETE FROM background_jobs
             WHERE status IN (' . $statuses . ')
               AND updated_at < DATE_SUB(UTC_TIMESTAMP(6), INTERVAL :days DAY)'
        );
        $statement->bindValue(':days', max(1, $days), PDO::PARAM_INT);
        $statement->execute();

        return $statement->rowCount();
    }

    private static function sanitizeError(string $error): string
    {
        return mb_substr(strip_tags($error), 0, 1000);
    }
}

<?php

declare(strict_types=1);

namespace App\Security;

use DateTimeImmutable;
use DateTimeZone;
use PDO;
use Throwable;

/**
 * Limita tentativas de login por e-mail + IP.
 *
 * Após MAX_ATTEMPTS falhas dentro da janela, a combinação fica bloqueada por
 * LOCK_MINUTES. A chave armazenada é um hash: e-mail e IP não ficam em claro.
 * Se a tabela ainda não existir (migration pendente), o controle falha aberto
 * para não impedir o login, mas registra o problema no log.
 */
final class LoginThrottle
{
    public function __construct(
        private readonly PDO $connection,
        private readonly int $maxAttempts = 5,
        private readonly int $windowMinutes = 15,
        private readonly int $lockMinutes = 15
    ) {
    }

    public static function fromEnvironment(PDO $connection): self
    {
        return new self(
            $connection,
            max(1, (int) (getenv('LOGIN_MAX_ATTEMPTS') ?: 5)),
            max(1, (int) (getenv('LOGIN_WINDOW_MINUTES') ?: 15)),
            max(1, (int) (getenv('LOGIN_LOCK_MINUTES') ?: 15))
        );
    }

    public static function key(string $email, string $ipAddress): string
    {
        return hash('sha256', strtolower(trim($email)) . '|' . $ipAddress);
    }

    /**
     * Minutos restantes de bloqueio, ou 0 se a tentativa é permitida.
     */
    public function lockedForMinutes(string $key): int
    {
        try {
            $statement = $this->connection->prepare(
                'SELECT locked_until FROM login_attempts WHERE throttle_key = :key LIMIT 1'
            );
            $statement->execute(['key' => $key]);
            $lockedUntil = $statement->fetchColumn();
        } catch (Throwable $throwable) {
            error_log('[login-throttle] ' . $throwable->getMessage());

            return 0;
        }

        if (!is_string($lockedUntil) || $lockedUntil === '') {
            return 0;
        }

        $remaining = (new DateTimeImmutable($lockedUntil, new DateTimeZone('UTC')))->getTimestamp()
            - $this->now()->getTimestamp();

        return $remaining > 0 ? (int) ceil($remaining / 60) : 0;
    }

    public function registerFailure(string $key): void
    {
        $now = $this->now();
        $windowStart = $now->modify(sprintf('-%d minutes', $this->windowMinutes))->format('Y-m-d H:i:s.u');
        $lockedUntil = $now->modify(sprintf('+%d minutes', $this->lockMinutes))->format('Y-m-d H:i:s.u');

        try {
            // Reinicia a contagem quando a janela anterior já expirou.
            $statement = $this->connection->prepare(
                'INSERT INTO login_attempts (throttle_key, attempts, first_attempt_at, last_attempt_at)
                 VALUES (:key, 1, :now_insert, :now_insert_last)
                 ON DUPLICATE KEY UPDATE
                    attempts = IF(first_attempt_at < :window_start, 1, attempts + 1),
                    first_attempt_at = IF(first_attempt_at < :window_start_reset, VALUES(first_attempt_at), first_attempt_at),
                    last_attempt_at = VALUES(last_attempt_at)'
            );
            $statement->execute([
                'key' => $key,
                'now_insert' => $now->format('Y-m-d H:i:s.u'),
                'now_insert_last' => $now->format('Y-m-d H:i:s.u'),
                'window_start' => $windowStart,
                'window_start_reset' => $windowStart,
            ]);

            $lock = $this->connection->prepare(
                'UPDATE login_attempts SET locked_until = :locked_until
                 WHERE throttle_key = :key AND attempts >= :max_attempts'
            );
            $lock->bindValue(':locked_until', $lockedUntil);
            $lock->bindValue(':key', $key);
            $lock->bindValue(':max_attempts', $this->maxAttempts, PDO::PARAM_INT);
            $lock->execute();
        } catch (Throwable $throwable) {
            error_log('[login-throttle] ' . $throwable->getMessage());
        }
    }

    public function clear(string $key): void
    {
        try {
            $statement = $this->connection->prepare('DELETE FROM login_attempts WHERE throttle_key = :key');
            $statement->execute(['key' => $key]);
        } catch (Throwable $throwable) {
            error_log('[login-throttle] ' . $throwable->getMessage());
        }
    }

    private function now(): DateTimeImmutable
    {
        return new DateTimeImmutable('now', new DateTimeZone('UTC'));
    }
}

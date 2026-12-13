<?php

declare(strict_types=1);

use Phinx\Migration\AbstractMigration;

/**
 * Controle de força bruta no login.
 *
 * A chave é um SHA-256 de e-mail + IP: nenhum dado pessoal fica em claro.
 */
final class CreateLoginAttempts extends AbstractMigration
{
    public function up(): void
    {
        $this->execute(
            "CREATE TABLE IF NOT EXISTS login_attempts (
                throttle_key CHAR(64) NOT NULL,
                attempts SMALLINT UNSIGNED NOT NULL DEFAULT 0,
                first_attempt_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
                last_attempt_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
                locked_until DATETIME(6) NULL,
                PRIMARY KEY (throttle_key),
                KEY idx_login_attempts_last_attempt (last_attempt_at)
            ) ENGINE=InnoDB DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci"
        );
    }

    public function down(): void
    {
        $this->execute('DROP TABLE IF EXISTS login_attempts');
    }
}

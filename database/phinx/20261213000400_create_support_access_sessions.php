<?php

declare(strict_types=1);

use Phinx\Migration\AbstractMigration;

/**
 * Sessões de acesso de suporte (Super-Admin no ambiente do cliente).
 *
 * Cada acesso tem motivo obrigatório, ticket opcional, prazo de expiração e
 * encerramento registrado. O estado vale no banco, não só na sessão PHP:
 * uma sessão expirada ou revogada deixa de autorizar a próxima requisição.
 */
final class CreateSupportAccessSessions extends AbstractMigration
{
    public function up(): void
    {
        $this->execute(
            "CREATE TABLE IF NOT EXISTS support_access_sessions (
                id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                super_admin_user_id INT NOT NULL,
                company_id BIGINT UNSIGNED NOT NULL,
                reason VARCHAR(500) NOT NULL,
                ticket_number VARCHAR(32) NULL,
                simulated_role VARCHAR(80) NULL,
                ip_address VARCHAR(45) NULL,
                user_agent VARCHAR(255) NULL,
                started_at DATETIME(6) NOT NULL,
                expires_at DATETIME(6) NOT NULL,
                last_seen_at DATETIME(6) NULL,
                ended_at DATETIME(6) NULL,
                end_reason ENUM('MANUAL', 'EXPIRED', 'REPLACED', 'LOGOUT', 'REVOKED') NULL,
                PRIMARY KEY (id),
                KEY idx_support_access_admin_active (super_admin_user_id, ended_at),
                KEY idx_support_access_company_started (company_id, started_at)
            ) ENGINE=InnoDB DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci"
        );
    }

    public function down(): void
    {
        $this->execute('DROP TABLE IF EXISTS support_access_sessions');
    }
}

<?php

declare(strict_types=1);

use Phinx\Migration\AbstractMigration;

/**
 * Tickets de suporte persistidos.
 *
 * Antes o ticket existia apenas como e-mail síncrono: se o SMTP falhasse, o
 * chamado se perdia. Agora ele é gravado e os e-mails saem pela fila.
 */
final class CreateSupportTickets extends AbstractMigration
{
    public function up(): void
    {
        $this->execute(
            "CREATE TABLE IF NOT EXISTS support_tickets (
                id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                ticket_number VARCHAR(32) NOT NULL,
                company_id BIGINT UNSIGNED NULL,
                user_id INT NULL,
                requester_name VARCHAR(120) NOT NULL,
                requester_email VARCHAR(255) NOT NULL,
                message TEXT NOT NULL,
                status ENUM('OPEN', 'IN_PROGRESS', 'RESOLVED', 'CLOSED') NOT NULL DEFAULT 'OPEN',
                ip_address VARCHAR(45) NULL,
                created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
                updated_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6) ON UPDATE CURRENT_TIMESTAMP(6),
                PRIMARY KEY (id),
                UNIQUE KEY uq_support_tickets_number (ticket_number),
                KEY idx_support_tickets_user_created (user_id, created_at),
                KEY idx_support_tickets_company_status (company_id, status, created_at)
            ) ENGINE=InnoDB DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci"
        );
    }

    public function down(): void
    {
        $this->execute('DROP TABLE IF EXISTS support_tickets');
    }
}

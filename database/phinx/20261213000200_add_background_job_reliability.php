<?php

declare(strict_types=1);

use Phinx\Migration\AbstractMigration;

/**
 * Confiabilidade da fila:
 * - unique_key: idempotência (o mesmo recibo/ticket nunca é enfileirado duas vezes);
 * - failed_at: momento em que o job esgotou as tentativas, para alertas e retry manual;
 * - índice de reserva/recuperação de jobs travados em PROCESSING.
 */
final class AddBackgroundJobReliability extends AbstractMigration
{
    public function up(): void
    {
        $this->execute(
            'ALTER TABLE background_jobs
                ADD COLUMN unique_key VARCHAR(191) NULL AFTER job_type,
                ADD COLUMN failed_at DATETIME(6) NULL AFTER completed_at,
                ADD UNIQUE KEY uq_background_jobs_unique_key (unique_key),
                ADD KEY idx_background_jobs_stale (status, reserved_at)'
        );
    }

    public function down(): void
    {
        $this->execute(
            'ALTER TABLE background_jobs
                DROP INDEX idx_background_jobs_stale,
                DROP INDEX uq_background_jobs_unique_key,
                DROP COLUMN failed_at,
                DROP COLUMN unique_key'
        );
    }
}

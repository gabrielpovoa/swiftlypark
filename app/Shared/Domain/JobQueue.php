<?php

declare(strict_types=1);

namespace App\Shared\Domain;

/**
 * Fila persistente de jobs em segundo plano.
 *
 * Ciclo de vida: PENDING -> PROCESSING -> COMPLETED
 *                                      -> PENDING (retry com backoff)
 *                                      -> FAILED  (tentativas esgotadas ou falha permanente)
 */
interface JobQueue
{
    /**
     * Enfileira um job. Com $uniqueKey, enfileirar de novo a mesma chave é
     * idempotente e devolve o id do job já existente.
     */
    public function enqueue(
        string $type,
        string $encryptedPayload,
        string $queue = 'default',
        int $maxAttempts = 5,
        ?string $uniqueKey = null
    ): int;

    public function reserve(string $queue = 'default'): ?array;

    public function complete(int $jobId): void;

    /** Devolve o job para nova tentativa (ou FAILED se esgotou as tentativas). */
    public function release(int $jobId, string $error, int $delaySeconds): void;

    /** Marca o job como FAILED imediatamente, sem novas tentativas. */
    public function fail(int $jobId, string $error): void;

    /**
     * Recupera jobs presos em PROCESSING há mais de $timeoutSeconds
     * (worker morto no meio da execução). Retorna quantos foram recuperados.
     */
    public function recoverStale(int $timeoutSeconds): int;
}

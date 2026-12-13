<?php

declare(strict_types=1);

namespace App\Shared\Application;

use App\Shared\Domain\JobQueue;
use App\Shared\Infrastructure\Security\EncryptedPayload;
use Throwable;

final class JobWorker
{
    /** Backoff exponencial: 30s, 60s, 120s, 240s... limitado a 1 hora. */
    private const BASE_DELAY_SECONDS = 30;
    private const MAX_DELAY_SECONDS = 3600;

    /** @var callable(string): void */
    private $logger;

    public function __construct(
        private readonly JobQueue $jobs,
        private readonly EncryptedPayload $cipher,
        private readonly JobRegistry $handlers,
        ?callable $logger = null
    ) {
        $this->logger = $logger ?? static function (string $message): void {
        };
    }

    /**
     * Processa no máximo um job da fila.
     *
     * @return bool true se um job foi reservado (com sucesso ou não),
     *              false se a fila estava vazia.
     */
    public function runOnce(string $queue = JobDispatcher::QUEUE_MAIL): bool
    {
        $job = $this->jobs->reserve($queue);
        if ($job === null) {
            return false;
        }

        $jobId = (int) $job['id'];
        $type = (string) $job['job_type'];
        $attempt = (int) ($job['attempts'] ?? 1);
        $startedAt = microtime(true);

        try {
            try {
                $payload = $this->cipher->decrypt((string) $job['encrypted_payload']);
            } catch (Throwable $throwable) {
                throw new PermanentJobFailure('Payload do job ilegível: ' . $throwable->getMessage(), 0, $throwable);
            }

            $this->handlers->handle($type, $payload);
            $this->jobs->complete($jobId);
            $this->log(sprintf(
                'job #%d %s concluído (tentativa %d, %.0f ms)',
                $jobId,
                $type,
                $attempt,
                (microtime(true) - $startedAt) * 1000
            ));
        } catch (PermanentJobFailure $failure) {
            $this->jobs->fail($jobId, $failure->getMessage());
            $this->log(sprintf('job #%d %s FALHOU definitivamente: %s', $jobId, $type, $failure->getMessage()));
        } catch (Throwable $throwable) {
            $delay = self::backoffSeconds($attempt);
            $this->jobs->release($jobId, $this->describe($throwable), $delay);
            $this->log(sprintf(
                'job #%d %s falhou na tentativa %d; nova tentativa em %ds: %s',
                $jobId,
                $type,
                $attempt,
                $delay,
                $throwable->getMessage()
            ));
        }

        return true;
    }

    public static function backoffSeconds(int $attempt): int
    {
        $attempt = max(1, min($attempt, 20));

        return (int) min(self::MAX_DELAY_SECONDS, self::BASE_DELAY_SECONDS * (2 ** ($attempt - 1)));
    }

    private function describe(Throwable $throwable): string
    {
        $message = $throwable->getMessage();
        $previous = $throwable->getPrevious();

        if ($previous !== null && $previous->getMessage() !== '') {
            $message .= ' | ' . $previous->getMessage();
        }

        return $message;
    }

    private function log(string $message): void
    {
        ($this->logger)($message);
    }
}

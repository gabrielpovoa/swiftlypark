<?php

declare(strict_types=1);

namespace App\Shared\Application;

use App\Shared\Domain\JobQueue;
use App\Shared\Infrastructure\Queue\PdoJobQueue;
use App\Shared\Infrastructure\Security\EncryptedPayload;
use PDO;

/**
 * Porta de entrada para enfileirar jobs.
 *
 * O payload é sempre cifrado (AES-256-GCM) antes de tocar o banco. Quando o
 * dispatcher usa a mesma conexão PDO de uma transação aberta, o job só é
 * gravado se a transação for confirmada (padrão "transactional outbox").
 */
final class JobDispatcher
{
    public const QUEUE_MAIL = 'mail';

    public function __construct(
        private readonly JobQueue $jobs,
        private readonly EncryptedPayload $cipher
    ) {
    }

    public static function fromConnection(PDO $connection): self
    {
        return new self(new PdoJobQueue($connection), EncryptedPayload::fromEnvironment());
    }

    /** @param array<string, mixed> $payload */
    public function dispatch(
        string $type,
        array $payload,
        string $queue = self::QUEUE_MAIL,
        int $maxAttempts = 5,
        ?string $uniqueKey = null
    ): int {
        return $this->jobs->enqueue(
            $type,
            $this->cipher->encrypt($payload),
            $queue,
            $maxAttempts,
            $uniqueKey
        );
    }
}

<?php

declare(strict_types=1);

namespace App\Services;

use App\Contracts\CheckoutReceiptMailerInterface;
use App\Shared\Domain\JobQueue;
use App\Shared\Infrastructure\Queue\PdoJobQueue;
use App\Shared\Infrastructure\Security\EncryptedPayload;
use PDO;

final class QueuedCheckoutReceiptMailer implements CheckoutReceiptMailerInterface
{
    public function __construct(
        private readonly JobQueue $jobs,
        private readonly EncryptedPayload $cipher
    ) {
    }

    public static function fromConnection(PDO $connection): self
    {
        return new self(
            new PdoJobQueue($connection),
            EncryptedPayload::fromEnvironment()
        );
    }

    public function sendReceipt(array $receipt): void
    {
        $this->jobs->enqueue(
            'mail.checkout_receipt',
            $this->cipher->encrypt($receipt),
            'mail',
            5,
            self::uniqueKey($receipt)
        );
    }

    /**
     * Um recibo por estadia: se o checkout for reprocessado, o e-mail não
     * é enfileirado (nem enviado) de novo.
     *
     * @param array<string, mixed> $receipt
     */
    public static function uniqueKey(array $receipt): ?string
    {
        $stayId = (int) ($receipt['stay_id'] ?? 0);

        return $stayId > 0
            ? sprintf('checkout_receipt:%d:%d', (int) ($receipt['company_id'] ?? 0), $stayId)
            : null;
    }
}

<?php

declare(strict_types=1);

require __DIR__ . '/../vendor/autoload.php';

use App\Contracts\PasswordRecoveryMailerInterface;
use App\Contracts\CheckoutReceiptMailerInterface;
use App\Shared\Application\DefaultJobHandlers;
use App\Shared\Application\JobRegistry;
use App\Shared\Application\JobWorker;
use App\Shared\Application\PermanentJobFailure;
use App\Shared\Domain\JobQueue;
use App\Shared\Infrastructure\Security\EncryptedPayload;
use App\Services\QueuedPasswordRecoveryMailer;
use App\Services\QueuedCheckoutReceiptMailer;

final class MemoryJobQueue implements JobQueue
{
    public array $jobs = [];
    public array $delays = [];

    public function enqueue(
        string $type,
        string $encryptedPayload,
        string $queue = 'default',
        int $maxAttempts = 5,
        ?string $uniqueKey = null
    ): int {
        if ($uniqueKey !== null) {
            foreach ($this->jobs as $job) {
                if ($job['unique_key'] === $uniqueKey) {
                    return $job['id'];
                }
            }
        }

        $id = count($this->jobs) + 1;
        $this->jobs[$id] = ['id' => $id, 'job_type' => $type, 'encrypted_payload' => $encryptedPayload,
            'unique_key' => $uniqueKey, 'attempts' => 0, 'max_attempts' => $maxAttempts, 'status' => 'PENDING',
            'last_error' => null];

        return $id;
    }

    public function reserve(string $queue = 'default'): ?array
    {
        foreach ($this->jobs as &$job) {
            if ($job['status'] === 'PENDING') {
                $job['status'] = 'PROCESSING';
                $job['attempts']++;

                return $job;
            }
        }

        return null;
    }

    public function complete(int $jobId): void
    {
        $this->jobs[$jobId]['status'] = 'COMPLETED';
    }

    public function release(int $jobId, string $error, int $delaySeconds): void
    {
        $this->delays[$jobId][] = $delaySeconds;
        $this->jobs[$jobId]['last_error'] = $error;
        $this->jobs[$jobId]['status'] = $this->jobs[$jobId]['attempts'] >= $this->jobs[$jobId]['max_attempts']
            ? 'FAILED' : 'PENDING';
    }

    public function fail(int $jobId, string $error): void
    {
        $this->jobs[$jobId]['status'] = 'FAILED';
        $this->jobs[$jobId]['last_error'] = $error;
    }

    public function recoverStale(int $timeoutSeconds): int
    {
        return 0;
    }
}

final class CapturingQueueMailer implements PasswordRecoveryMailerInterface
{
    public array $messages = [];
    public function sendOtp(string $email, string $otp, int $ttlMinutes): void { $this->messages[] = compact('email', 'otp'); }
    public function sendTemporaryPassword(string $email, string $temporaryPassword): void { $this->messages[] = compact('email', 'temporaryPassword'); }
    public function sendReactivationPassword(string $email, string $temporaryPassword): void { $this->messages[] = compact('email', 'temporaryPassword'); }
}

final class CapturingReceiptMailer implements CheckoutReceiptMailerInterface
{
    public array $receipts = [];
    public function sendReceipt(array $receipt): void { $this->receipts[] = $receipt; }
}

function assertJob(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

// --- Criptografia do payload -------------------------------------------------
$cipher = new EncryptedPayload('test-job-queue-key-with-32-characters');
$encrypted = $cipher->encrypt(['email' => 'user@example.test', 'temporaryPassword' => 'Secret123']);
assertJob(
    !str_contains($encrypted, 'Secret123') && $cipher->decrypt($encrypted)['temporaryPassword'] === 'Secret123',
    'Payload não foi cifrado/decriptado corretamente.'
);
$tamperRejected = false;
try {
    $cipher->decrypt(substr($encrypted, 0, -2) . 'AA');
} catch (RuntimeException) {
    $tamperRejected = true;
}
assertJob($tamperRejected, 'Payload adulterado foi aceito.');

// --- Fluxo feliz com o catálogo padrão --------------------------------------
$queue = new MemoryJobQueue();
$mailer = new CapturingQueueMailer();
$receiptMailer = new CapturingReceiptMailer();
$worker = new JobWorker($queue, $cipher, DefaultJobHandlers::build($mailer, $receiptMailer));

(new QueuedPasswordRecoveryMailer($queue, $cipher))->sendTemporaryPassword('user@example.test', 'Secret123');
$worker->runOnce('mail');
assertJob(
    $queue->jobs[1]['status'] === 'COMPLETED' && $mailer->messages[0]['temporaryPassword'] === 'Secret123',
    'Worker não concluiu o job de e-mail.'
);

$receipt = ['recipient_email' => 'operator@example.test', 'company_id' => 3, 'stay_id' => 27];
$receiptQueue = new QueuedCheckoutReceiptMailer($queue, $cipher);
$receiptQueue->sendReceipt($receipt);
$worker->runOnce('mail');
assertJob(
    $queue->jobs[2]['status'] === 'COMPLETED' && $receiptMailer->receipts[0]['stay_id'] === 27,
    'Worker não concluiu o recibo de checkout.'
);

// --- Idempotência: mesmo recibo não é enfileirado duas vezes -----------------
$receiptQueue->sendReceipt($receipt);
assertJob(count($queue->jobs) === 2, 'Recibo da mesma estadia foi enfileirado de novo.');
assertJob(
    QueuedCheckoutReceiptMailer::uniqueKey($receipt) === 'checkout_receipt:3:27',
    'Chave de idempotência do recibo divergiu.'
);

// --- Falha transitória: retry com backoff exponencial ------------------------
$flaky = new MemoryJobQueue();
$calls = 0;
$registry = (new JobRegistry())->register('test.flaky', function () use (&$calls): void {
    $calls++;
    throw new RuntimeException('SMTP indisponível');
});
$flakyWorker = new JobWorker($flaky, $cipher, $registry);
$flaky->enqueue('test.flaky', $cipher->encrypt([]), 'mail', 3);
while ($flakyWorker->runOnce('mail')) {
}
assertJob($calls === 3 && $flaky->jobs[1]['status'] === 'FAILED', 'Retry não respeitou max_attempts.');
assertJob($flaky->delays[1] === [30, 60, 120], 'Backoff exponencial divergiu: ' . json_encode($flaky->delays[1]));
assertJob(JobWorker::backoffSeconds(20) === 3600, 'Backoff não foi limitado a 1 hora.');

// --- Falha permanente: sem novas tentativas ----------------------------------
$permanent = new MemoryJobQueue();
$permanentCalls = 0;
$permanentWorker = new JobWorker($permanent, $cipher, (new JobRegistry())->register(
    'test.permanent',
    function () use (&$permanentCalls): void {
        $permanentCalls++;
        throw new PermanentJobFailure('destinatário inválido');
    }
));
$permanent->enqueue('test.permanent', $cipher->encrypt([]), 'mail', 5);
while ($permanentWorker->runOnce('mail')) {
}
assertJob(
    $permanentCalls === 1 && $permanent->jobs[1]['status'] === 'FAILED',
    'Falha permanente foi repetida.'
);

// --- Tipo desconhecido e payload corrompido falham sem retry -----------------
$unknown = new MemoryJobQueue();
$unknown->enqueue('test.unknown', $cipher->encrypt([]), 'mail', 5);
$unknown->enqueue('mail.password_otp', 'payload-corrompido', 'mail', 5);
$unknownWorker = new JobWorker($unknown, $cipher, DefaultJobHandlers::build($mailer, $receiptMailer));
while ($unknownWorker->runOnce('mail')) {
}
assertJob(
    $unknown->jobs[1]['status'] === 'FAILED' && $unknown->jobs[2]['status'] === 'FAILED'
        && $unknown->jobs[1]['attempts'] === 1 && $unknown->jobs[2]['attempts'] === 1,
    'Job sem handler ou com payload corrompido foi reprocessado.'
);

// --- Catálogo cobre todos os jobs que a aplicação despacha -------------------
$types = DefaultJobHandlers::build($mailer, $receiptMailer)->types();
foreach ([
    'mail.password_otp',
    'mail.temporary_password',
    'mail.reactivation_password',
    'mail.checkout_receipt',
    'mail.account_created',
    'mail.support_ticket.team',
    'mail.support_ticket.confirmation',
    'mail.support_access.notice',
] as $expectedType) {
    assertJob(in_array($expectedType, $types, true), "Job {$expectedType} não está registrado no worker.");
}

echo "Background job queue test passed\n";

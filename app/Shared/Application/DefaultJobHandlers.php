<?php

declare(strict_types=1);

namespace App\Shared\Application;

use App\Contracts\CheckoutReceiptMailerInterface;
use App\Contracts\PasswordRecoveryMailerInterface;
use App\Services\CheckoutReceiptMailer;
use App\Services\NotificationService;
use App\Services\PasswordRecoveryMailer;
use App\Support\Application\OpenSupportTicket;
use App\Support\Application\SupportAccessService;
use App\Support\Infrastructure\SupportAccessNoticeMailer;
use App\Support\Infrastructure\SupportTicketMailer;

/**
 * Catálogo de jobs conhecidos pelo worker.
 *
 * Para criar um job novo: escolha um tipo ("mail.algo"), registre o handler
 * aqui e enfileire com JobDispatcher::dispatch().
 */
final class DefaultJobHandlers
{
    public static function build(
        ?PasswordRecoveryMailerInterface $passwordMailer = null,
        ?CheckoutReceiptMailerInterface $receiptMailer = null,
        ?SupportTicketMailer $ticketMailer = null,
        ?SupportAccessNoticeMailer $supportNoticeMailer = null,
        ?NotificationService $accountMailer = null
    ): JobRegistry {
        $passwordMailer ??= new PasswordRecoveryMailer();
        $receiptMailer ??= new CheckoutReceiptMailer();
        $ticketMailer ??= new SupportTicketMailer();
        $supportNoticeMailer ??= new SupportAccessNoticeMailer();
        $accountMailer ??= new NotificationService();

        return (new JobRegistry())
            ->register('mail.password_otp', static fn (array $payload) => $passwordMailer->sendOtp(
                (string) $payload['email'],
                (string) $payload['otp'],
                (int) $payload['ttlMinutes']
            ))
            ->register('mail.temporary_password', static fn (array $payload) => $passwordMailer->sendTemporaryPassword(
                (string) $payload['email'],
                (string) $payload['temporaryPassword']
            ))
            ->register('mail.reactivation_password', static fn (array $payload) => $passwordMailer->sendReactivationPassword(
                (string) $payload['email'],
                (string) $payload['temporaryPassword']
            ))
            ->register(NotificationService::JOB_ACCOUNT_CREATED, static fn (array $payload) => $accountMailer->sendAccountCreated($payload))
            ->register('mail.checkout_receipt', static fn (array $payload) => $receiptMailer->sendReceipt($payload))
            ->register(OpenSupportTicket::JOB_TEAM_NOTIFICATION, static fn (array $payload) => $ticketMailer->notifyTeam($payload))
            ->register(OpenSupportTicket::JOB_REQUESTER_CONFIRMATION, static fn (array $payload) => $ticketMailer->confirmToRequester($payload))
            ->register(SupportAccessService::JOB_TENANT_NOTICE, static fn (array $payload) => $supportNoticeMailer->send($payload));
    }
}

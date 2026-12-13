<?php

declare(strict_types=1);

namespace App\Support\Application;

use App\Security\InputSanitizer;
use App\Shared\Application\JobDispatcher;
use App\Support\Domain\SupportTicketRepository;
use App\Support\Domain\SupportValidationException;
use DateTimeImmutable;
use DateTimeZone;
use RuntimeException;

/**
 * Abre um ticket de suporte de forma confiável.
 *
 * 1. valida e limita a frequência por usuário;
 * 2. grava o ticket;
 * 3. enfileira, na MESMA transação, o aviso para a equipe e a confirmação
 *    para o solicitante.
 *
 * O usuário recebe o número do ticket na hora; o SMTP fica com o worker, com
 * retry e backoff. Se o SMTP estiver fora, o chamado não se perde.
 */
final class OpenSupportTicket
{
    public const JOB_TEAM_NOTIFICATION = 'mail.support_ticket.team';
    public const JOB_REQUESTER_CONFIRMATION = 'mail.support_ticket.confirmation';

    private const MIN_MESSAGE_LENGTH = 10;
    private const MAX_MESSAGE_LENGTH = 5000;
    private const TICKET_ALPHABET = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';

    public function __construct(
        private readonly SupportTicketRepository $tickets,
        private readonly JobDispatcher $jobs,
        private readonly InputSanitizer $sanitizer = new InputSanitizer(),
        private readonly int $hourlyLimit = 5
    ) {
    }

    /**
     * @param array{
     *     user_id: int|null,
     *     company_id: int|null,
     *     company_name?: string|null,
     *     name: mixed,
     *     email: mixed,
     *     message: mixed,
     *     ip_address?: string|null
     * } $request
     * @return array{ticket_number: string, id: int}
     */
    public function open(array $request): array
    {
        $name = $this->sanitizer->text($request['name'] ?? '', 120);
        $email = strtolower(trim((string) ($request['email'] ?? '')));
        $message = $this->sanitizer->text($request['message'] ?? '', self::MAX_MESSAGE_LENGTH);
        $userId = isset($request['user_id']) ? (int) $request['user_id'] : null;
        $companyId = isset($request['company_id']) && (int) $request['company_id'] > 0
            ? (int) $request['company_id']
            : null;

        if ($name === '') {
            throw new SupportValidationException('Informe seu nome.');
        }

        if (strlen($email) > 255 || filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            throw new SupportValidationException('Informe um e-mail válido para retorno.');
        }

        if (mb_strlen($message) < self::MIN_MESSAGE_LENGTH) {
            throw new SupportValidationException(sprintf(
                'Descreva sua solicitação com pelo menos %d caracteres.',
                self::MIN_MESSAGE_LENGTH
            ));
        }

        $now = new DateTimeImmutable('now', new DateTimeZone('UTC'));

        if ($userId !== null
            && $this->tickets->countCreatedByUserSince($userId, $now->modify('-1 hour')) >= $this->hourlyLimit
        ) {
            throw new SupportValidationException(
                'Você atingiu o limite de tickets por hora. Aguarde um pouco ou responda um ticket já aberto.'
            );
        }

        $ticketNumber = $this->newTicketNumber($now);
        $ticket = [
            'ticket_number' => $ticketNumber,
            'company_id' => $companyId,
            'user_id' => $userId,
            'requester_name' => $name,
            'requester_email' => $email,
            'message' => $message,
            'ip_address' => $request['ip_address'] ?? null,
            'created_at' => $now->format('Y-m-d H:i:s.u'),
        ];
        $mailPayload = [
            'ticket_number' => $ticketNumber,
            'requester_name' => $name,
            'requester_email' => $email,
            'message' => $message,
            'company_name' => (string) ($request['company_name'] ?? ''),
            'company_id' => $companyId,
            'opened_at' => $now->setTimezone(new DateTimeZone('America/Sao_Paulo'))->format('d/m/Y H:i'),
        ];

        $id = $this->tickets->transactional(function () use ($ticket, $mailPayload, $ticketNumber): int {
            $id = $this->tickets->insert($ticket);
            $this->jobs->dispatch(
                self::JOB_TEAM_NOTIFICATION,
                $mailPayload,
                JobDispatcher::QUEUE_MAIL,
                8,
                'support_ticket:team:' . $ticketNumber
            );
            $this->jobs->dispatch(
                self::JOB_REQUESTER_CONFIRMATION,
                $mailPayload,
                JobDispatcher::QUEUE_MAIL,
                5,
                'support_ticket:confirmation:' . $ticketNumber
            );

            return $id;
        });

        return ['ticket_number' => $ticketNumber, 'id' => $id];
    }

    private function newTicketNumber(DateTimeImmutable $now): string
    {
        for ($attempt = 0; $attempt < 5; $attempt++) {
            $suffix = '';
            for ($i = 0; $i < 6; $i++) {
                $suffix .= self::TICKET_ALPHABET[random_int(0, strlen(self::TICKET_ALPHABET) - 1)];
            }

            $number = sprintf('TK-%s-%s', $now->format('Ymd'), $suffix);
            if (!$this->tickets->ticketNumberExists($number)) {
                return $number;
            }
        }

        throw new RuntimeException('Não foi possível gerar um número de ticket único.');
    }
}

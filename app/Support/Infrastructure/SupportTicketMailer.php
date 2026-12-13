<?php

declare(strict_types=1);

namespace App\Support\Infrastructure;

use App\Shared\Application\PermanentJobFailure;
use App\Shared\Infrastructure\Mail\SmtpMailerFactory;
use PHPMailer\PHPMailer\Exception;
use RuntimeException;

/**
 * E-mails de ticket de suporte, enviados pelo worker.
 *
 * Todo conteúdo vindo do usuário é escapado; nome e assunto passam por
 * SmtpMailerFactory::headerSafe() para evitar injeção de cabeçalhos.
 */
final class SupportTicketMailer
{
    /** @param array<string, mixed> $ticket */
    public function notifyTeam(array $ticket): void
    {
        $teamAddress = trim((string) (getenv('SUPPORT_TEAM_EMAIL') ?: getenv('MAIL_FROM_ADDRESS') ?: getenv('MAIL_USERNAME')));
        if (filter_var($teamAddress, FILTER_VALIDATE_EMAIL) === false) {
            // Configuração ausente pode ser corrigida: o job volta para a fila.
            throw new RuntimeException('SUPPORT_TEAM_EMAIL não configurado no ambiente do worker.');
        }

        $requesterEmail = $this->validEmail($ticket['requester_email'] ?? null);
        $number = SmtpMailerFactory::headerSafe((string) ($ticket['ticket_number'] ?? ''), 40);
        $name = SmtpMailerFactory::headerSafe((string) ($ticket['requester_name'] ?? 'Usuário'), 120);

        $this->send(
            $teamAddress,
            'Equipe SwiftlyPark',
            sprintf('[%s] Novo ticket de %s', $number, $name),
            $this->html($ticket, 'Novo ticket recebido', 'Um novo chamado foi aberto por um usuário da plataforma.'),
            $this->text($ticket, 'Novo ticket recebido'),
            $requesterEmail,
            $name
        );
    }

    /** @param array<string, mixed> $ticket */
    public function confirmToRequester(array $ticket): void
    {
        $requesterEmail = $this->validEmail($ticket['requester_email'] ?? null);
        $number = SmtpMailerFactory::headerSafe((string) ($ticket['ticket_number'] ?? ''), 40);

        $this->send(
            $requesterEmail,
            SmtpMailerFactory::headerSafe((string) ($ticket['requester_name'] ?? ''), 120),
            sprintf('Recebemos seu chamado %s', $number),
            $this->html(
                $ticket,
                'Recebemos seu chamado',
                'Nossa equipe já foi avisada e responderá por este e-mail. Guarde o número do ticket.'
            ),
            $this->text($ticket, 'Recebemos seu chamado'),
            null,
            null
        );
    }

    private function send(
        string $to,
        string $toName,
        string $subject,
        string $html,
        string $text,
        ?string $replyTo,
        ?string $replyToName
    ): void {
        try {
            $mailer = SmtpMailerFactory::create();
            $mailer->addAddress($to, $toName);
            if ($replyTo !== null) {
                $mailer->addReplyTo($replyTo, (string) $replyToName);
            }
            $mailer->isHTML(true);
            $mailer->Subject = SmtpMailerFactory::headerSafe($subject, 200);
            $mailer->Body = $html;
            $mailer->AltBody = $text;
            $mailer->send();
        } catch (Exception $exception) {
            throw new RuntimeException('Falha SMTP ao enviar e-mail de ticket.', 0, $exception);
        }
    }

    private function validEmail(mixed $email): string
    {
        $email = filter_var(trim((string) $email), FILTER_VALIDATE_EMAIL);
        if ($email === false) {
            throw new PermanentJobFailure('E-mail do solicitante inválido no ticket.');
        }

        return $email;
    }

    /** @param array<string, mixed> $ticket */
    private function html(array $ticket, string $title, string $intro): string
    {
        $title = $this->escape($title);
        $intro = $this->escape($intro);
        $number = $this->escape($ticket['ticket_number'] ?? '');
        $name = $this->escape($ticket['requester_name'] ?? '');
        $email = $this->escape($ticket['requester_email'] ?? '');
        $company = $this->escape(($ticket['company_name'] ?? '') !== '' ? $ticket['company_name'] : 'Sem empresa ativa');
        $openedAt = $this->escape($ticket['opened_at'] ?? '');
        $message = nl2br($this->escape($ticket['message'] ?? ''), false);

        return <<<HTML
<!DOCTYPE html>
<html lang="pt-BR"><head><meta charset="UTF-8"><meta name="viewport" content="width=device-width, initial-scale=1.0"><title>{$title}</title></head>
<body style="margin:0;padding:0;background:#f0f2f5;font-family:Arial,sans-serif;color:#334155">
<table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="padding:24px 12px"><tr><td align="center">
<table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="max-width:600px;background:#fff;border-radius:20px;overflow:hidden;border:1px solid #e2e8f0">
<tr><td align="center" style="background:#0b0e14;padding:32px 20px;color:#fff">
<div style="display:inline-block;background:#3b82f6;border-radius:12px;padding:10px 14px;font-size:22px;font-weight:900;font-style:italic">P</div>
<h1 style="margin:14px 0 0;font-size:18px;letter-spacing:1px;text-transform:uppercase">{$title}</h1></td></tr>
<tr><td style="padding:32px;font-size:15px;line-height:1.6">
<p style="margin:0 0 20px;color:#64748b;text-align:center">{$intro}</p>
<table role="presentation" width="100%" cellspacing="0" cellpadding="8" style="border-collapse:collapse;margin-bottom:20px">
<tr><td style="color:#64748b">Ticket</td><td align="right"><strong style="font-family:monospace;letter-spacing:2px">{$number}</strong></td></tr>
<tr><td style="color:#64748b">Solicitante</td><td align="right"><strong>{$name}</strong><br><span style="color:#64748b;font-size:13px">{$email}</span></td></tr>
<tr><td style="color:#64748b">Empresa</td><td align="right">{$company}</td></tr>
<tr><td style="color:#64748b">Aberto em</td><td align="right">{$openedAt}</td></tr>
</table>
<div style="padding:20px;background:#f8fafc;border-radius:16px;border:1px solid #f1f5f9;color:#0f172a">{$message}</div>
</td></tr>
<tr><td style="padding:16px 32px;background:#f8fafc;color:#94a3b8;font-size:12px;text-align:center">SwiftlyPark · Central de suporte</td></tr>
</table></td></tr></table></body></html>
HTML;
    }

    /** @param array<string, mixed> $ticket */
    private function text(array $ticket, string $title): string
    {
        return sprintf(
            "%s\n\nTicket: %s\nSolicitante: %s <%s>\nEmpresa: %s\nAberto em: %s\n\n%s\n",
            $title,
            $this->plain($ticket['ticket_number'] ?? ''),
            $this->plain($ticket['requester_name'] ?? ''),
            $this->plain($ticket['requester_email'] ?? ''),
            $this->plain(($ticket['company_name'] ?? '') !== '' ? $ticket['company_name'] : 'Sem empresa ativa'),
            $this->plain($ticket['opened_at'] ?? ''),
            $this->plain($ticket['message'] ?? '')
        );
    }

    private function escape(mixed $value): string
    {
        return htmlspecialchars($this->plain($value), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    private function plain(mixed $value): string
    {
        return trim(strip_tags((string) $value));
    }
}

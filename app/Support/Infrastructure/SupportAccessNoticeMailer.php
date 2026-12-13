<?php

declare(strict_types=1);

namespace App\Support\Infrastructure;

use App\Shared\Application\PermanentJobFailure;
use App\Shared\Infrastructure\Mail\SmtpMailerFactory;
use PHPMailer\PHPMailer\Exception;
use RuntimeException;

/**
 * Avisa os administradores de uma empresa que a equipe SwiftlyPark acessou
 * o ambiente dela em modo suporte (transparência / LGPD).
 */
final class SupportAccessNoticeMailer
{
    /** @param array<string, mixed> $notice */
    public function send(array $notice): void
    {
        $email = filter_var(trim((string) ($notice['recipient_email'] ?? '')), FILTER_VALIDATE_EMAIL);
        if ($email === false) {
            throw new PermanentJobFailure('Destinatário inválido para o aviso de acesso de suporte.');
        }

        $company = $this->escape($notice['company_name'] ?? '');
        $reason = nl2br($this->escape($notice['reason'] ?? ''), false);
        $ticket = $this->escape(($notice['ticket_number'] ?? '') !== '' ? $notice['ticket_number'] : 'Não informado');
        $startedAt = $this->escape($notice['started_at'] ?? '');
        $expiresAt = $this->escape($notice['expires_at'] ?? '');

        $html = <<<HTML
<!DOCTYPE html>
<html lang="pt-BR"><head><meta charset="UTF-8"><title>Acesso de suporte</title></head>
<body style="margin:0;padding:24px 12px;background:#f1f5f9;font-family:Arial,sans-serif;color:#0f172a">
<table role="presentation" width="100%" cellspacing="0" cellpadding="0"><tr><td align="center">
<table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="max-width:600px;background:#fff;border-radius:20px;overflow:hidden">
<tr><td style="padding:26px 30px;background:#78350f;color:#fff"><div style="font-size:12px;letter-spacing:2px;text-transform:uppercase;color:#fde68a">{$company}</div>
<h1 style="margin:8px 0 0;font-size:22px">A equipe SwiftlyPark acessou seu ambiente</h1></td></tr>
<tr><td style="padding:28px 30px;line-height:1.6">
<p style="margin-top:0;color:#475569">Um especialista de suporte iniciou um acesso assistido ao ambiente da sua empresa. Todas as ações realizadas ficam registradas na auditoria.</p>
<table role="presentation" width="100%" cellspacing="0" cellpadding="8" style="border-collapse:collapse">
<tr><td style="color:#64748b">Início</td><td align="right">{$startedAt}</td></tr>
<tr><td style="color:#64748b">Expira em</td><td align="right">{$expiresAt}</td></tr>
<tr><td style="color:#64748b">Ticket</td><td align="right">{$ticket}</td></tr>
</table>
<p style="margin:18px 0 6px;color:#64748b">Motivo informado:</p>
<div style="padding:16px;background:#fffbeb;border:1px solid #fde68a;border-radius:12px">{$reason}</div>
<p style="margin:22px 0 0;color:#94a3b8;font-size:12px">Não reconhece este acesso? Responda a este e-mail ou abra um ticket.</p>
</td></tr></table></td></tr></table></body></html>
HTML;

        try {
            $mailer = SmtpMailerFactory::create();
            $mailer->addAddress($email, SmtpMailerFactory::headerSafe((string) ($notice['recipient_name'] ?? ''), 120));
            $mailer->isHTML(true);
            $mailer->Subject = SmtpMailerFactory::headerSafe(
                'Acesso de suporte ao ambiente ' . (string) ($notice['company_name'] ?? ''),
                200
            );
            $mailer->Body = $html;
            $mailer->AltBody = sprintf(
                "A equipe SwiftlyPark iniciou um acesso de suporte ao ambiente %s.\nInício: %s\nExpira em: %s\nTicket: %s\nMotivo: %s\n",
                $this->plain($notice['company_name'] ?? ''),
                $this->plain($notice['started_at'] ?? ''),
                $this->plain($notice['expires_at'] ?? ''),
                $this->plain(($notice['ticket_number'] ?? '') !== '' ? $notice['ticket_number'] : 'Não informado'),
                $this->plain($notice['reason'] ?? '')
            );
            $mailer->send();
        } catch (Exception $exception) {
            throw new RuntimeException('Falha SMTP ao enviar aviso de acesso de suporte.', 0, $exception);
        }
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

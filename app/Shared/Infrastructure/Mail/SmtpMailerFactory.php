<?php

declare(strict_types=1);

namespace App\Shared\Infrastructure\Mail;

use PHPMailer\PHPMailer\PHPMailer;
use RuntimeException;

/**
 * Configuração SMTP única para todos os e-mails da aplicação.
 *
 * Lê MAIL_HOST, MAIL_PORT, MAIL_USERNAME, MAIL_PASSWORD, MAIL_ENCRYPTION,
 * MAIL_FROM_ADDRESS e MAIL_FROM_NAME do ambiente. Configuração incompleta
 * gera RuntimeException (o job volta para a fila e é tentado novamente).
 */
final class SmtpMailerFactory
{
    public static function create(): PHPMailer
    {
        $host = trim((string) getenv('MAIL_HOST'));
        $username = trim((string) getenv('MAIL_USERNAME'));
        $password = (string) getenv('MAIL_PASSWORD');
        $port = (int) getenv('MAIL_PORT');

        if ($host === '' || $username === '' || $password === '' || $port < 1) {
            throw new RuntimeException('Configuração SMTP incompleta no ambiente do worker.');
        }

        $encryption = strtolower(trim((string) (getenv('MAIL_ENCRYPTION') ?: 'tls')));

        $mailer = new PHPMailer(true);
        $mailer->isSMTP();
        $mailer->Host = $host;
        $mailer->SMTPAuth = true;
        $mailer->Username = $username;
        $mailer->Password = $password;
        $mailer->Port = $port;
        $mailer->Timeout = max(5, (int) (getenv('MAIL_TIMEOUT') ?: 20));
        $mailer->CharSet = 'UTF-8';
        $mailer->Encoding = 'base64';
        $mailer->SMTPSecure = match ($encryption) {
            'ssl', 'smtps' => PHPMailer::ENCRYPTION_SMTPS,
            'none', '' => '',
            default => PHPMailer::ENCRYPTION_STARTTLS,
        };
        $mailer->setFrom(
            trim((string) (getenv('MAIL_FROM_ADDRESS') ?: $username)),
            self::headerSafe((string) (getenv('MAIL_FROM_NAME') ?: 'SwiftlyPark'))
        );

        return $mailer;
    }

    /**
     * Remove quebras de linha e caracteres de controle de valores usados em
     * cabeçalhos (nome do remetente, assunto), impedindo header injection.
     */
    public static function headerSafe(string $value, int $maxLength = 150): string
    {
        $value = preg_replace('/[\r\n\t\x00-\x1F\x7F]+/u', ' ', strip_tags($value)) ?? '';

        return mb_substr(trim($value), 0, $maxLength);
    }
}

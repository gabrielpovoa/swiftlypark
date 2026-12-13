<?php

declare(strict_types=1);

$root = dirname(__DIR__);
$worker = file_get_contents($root . '/cli/worker.php');
$compose = file_get_contents($root . '/compose.yaml');
$mailer = file_get_contents($root . '/app/Services/PasswordRecoveryMailer.php');
$smtp = file_get_contents($root . '/app/Shared/Infrastructure/Mail/SmtpMailerFactory.php');

if ($worker === false || $compose === false || $mailer === false || $smtp === false) {
    throw new RuntimeException('Não foi possível carregar os arquivos do fluxo de e-mail.');
}

if (
    !str_contains($worker, "config/env.php")
    || !str_contains($worker, "loadEnv(dirname(__DIR__) . '/.env')")
) {
    throw new RuntimeException('O worker deve carregar o ambiente pelo config/env.php.');
}

if (
    preg_match('/^  worker:\R/m', $compose) !== 1
    || !str_contains($compose, 'command: php cli/worker.php')
    || !str_contains($compose, 'restart: always')
) {
    throw new RuntimeException('O worker de e-mail deve ser um serviço persistente do Docker Compose.');
}

foreach (['MAIL_HOST', 'MAIL_PORT', 'MAIL_USERNAME', 'MAIL_PASSWORD', 'MAIL_ENCRYPTION'] as $variable) {
    if (!str_contains($smtp, "getenv('{$variable}')")) {
        throw new RuntimeException("SmtpMailerFactory não utiliza {$variable} do ambiente.");
    }
}

// Todos os mailers usam a configuração SMTP central (sem cópias divergentes).
foreach ([
    'app/Services/PasswordRecoveryMailer.php',
    'app/Services/CheckoutReceiptMailer.php',
    'app/Services/NotificationService.php',
    'app/Support/Infrastructure/SupportTicketMailer.php',
    'app/Support/Infrastructure/SupportAccessNoticeMailer.php',
] as $mailerFile) {
    $source = (string) file_get_contents($root . '/' . $mailerFile);
    if (!str_contains($source, 'SmtpMailerFactory::create()') || str_contains($source, 'new PHPMailer(')) {
        throw new RuntimeException("{$mailerFile} deve usar SmtpMailerFactory.");
    }
}

// O ticket de suporte não pode mais enviar SMTP de forma síncrona na requisição.
$contact = (string) file_get_contents($root . '/app/Controllers/ContactController.php');
if (str_contains($contact, 'PHPMailer') || !str_contains($contact, 'OpenSupportTicket')) {
    throw new RuntimeException('O ticket de suporte deve ser gravado e enviado pela fila.');
}

if (!str_contains($worker, 'recoverStale(')) {
    throw new RuntimeException('O worker deve recuperar jobs travados em PROCESSING.');
}

if (substr_count($mailer, 'isHTML(true)') < 2) {
    throw new RuntimeException('As mensagens com template HTML devem ser enviadas como HTML.');
}

echo "Reliable email delivery test passed\n";

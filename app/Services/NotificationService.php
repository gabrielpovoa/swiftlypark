<?php

declare(strict_types=1);

namespace App\Services;

use App\Shared\Application\JobDispatcher;
use App\Shared\Application\PermanentJobFailure;
use App\Shared\Infrastructure\Mail\SmtpMailerFactory;
use PDO;
use PHPMailer\PHPMailer\Exception;
use RuntimeException;

/**
 * E-mail de boas-vindas ao criar uma conta.
 *
 * Antes o envio era SMTP síncrono dentro da requisição: com o servidor de
 * e-mail lento ou fora do ar, a criação de usuário travava por minutos.
 * Agora a requisição só enfileira o job (mail.account_created) e o worker
 * faz o envio com retry.
 */
final class NotificationService
{
    public const JOB_ACCOUNT_CREATED = 'mail.account_created';

    /**
     * Informe $jobs ou $connection. Com $connection, o dispatcher só é criado
     * quando um e-mail for de fato enfileirado.
     */
    public function __construct(
        private ?JobDispatcher $jobs = null,
        private readonly ?PDO $connection = null
    ) {
    }

    public function accountCreated(
        string $email,
        string $name,
        string $companyName
    ): void {
        if ($this->jobs === null && $this->connection !== null) {
            $this->jobs = JobDispatcher::fromConnection($this->connection);
        }

        if ($this->jobs === null) {
            return;
        }

        $this->jobs->dispatch(
            self::JOB_ACCOUNT_CREATED,
            ['email' => $email, 'name' => $name, 'company_name' => $companyName],
            JobDispatcher::QUEUE_MAIL,
            5
        );
    }

    /**
     * Executado pelo worker.
     *
     * @param array<string, mixed> $payload
     */
    public function sendAccountCreated(array $payload): void
    {
        $email = filter_var(trim((string) ($payload['email'] ?? '')), FILTER_VALIDATE_EMAIL);
        if ($email === false) {
            throw new PermanentJobFailure('Destinatário inválido para o e-mail de boas-vindas.');
        }

        $name = SmtpMailerFactory::headerSafe((string) ($payload['name'] ?? ''), 120);
        $companyName = SmtpMailerFactory::headerSafe((string) ($payload['company_name'] ?? ''), 150);

        try {
            $mailer = SmtpMailerFactory::create();
            $mailer->addAddress($email, $name);
            $mailer->isHTML(false);
            $mailer->Subject = 'Conta Criada - Bem-vindo ao SwiftlyPark';
            $mailer->Body = sprintf(
                "Olá, %s.\n\nSua conta SwiftlyPark foi criada para a empresa %s.\n"
                . "Use o e-mail %s para entrar. Na primeira autenticação, você deverá alterar sua senha.\n",
                $name,
                $companyName,
                $email
            );
            $mailer->send();
        } catch (Exception $exception) {
            throw new RuntimeException('Não foi possível enviar o e-mail de boas-vindas.', 0, $exception);
        }
    }
}

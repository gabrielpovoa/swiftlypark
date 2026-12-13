<?php
namespace App\Controllers;

use App\Context\IdentityContext;
use App\Context\TenantContext;
use App\Support\Application\OpenSupportTicket;
use App\Support\Domain\SupportValidationException;
use App\Support\Infrastructure\PdoSupportTicketRepository;
use App\Shared\Application\JobDispatcher;
use Config\Database;
use Core\Controller;
use Throwable;

/**
 * Central de tickets de suporte.
 *
 * O ticket é gravado no banco e os e-mails (equipe + confirmação ao
 * solicitante) saem pela fila de jobs. A resposta é imediata e não depende
 * do SMTP estar disponível.
 */
class ContactController extends Controller
{
    private const FLASH_KEY = '_contact_flash';

    public function index()
    {
        $flash = $_SESSION[self::FLASH_KEY] ?? [];
        unset($_SESSION[self::FLASH_KEY]);

        $identity = IdentityContext::current();
        $recentTickets = [];

        try {
            $recentTickets = (new PdoSupportTicketRepository((new Database())->connect()))
                ->recentByUser($identity->userId(), 5);
        } catch (Throwable $throwable) {
            // Tabela ainda não migrada não deve derrubar a página de contato.
            error_log('[contact] ' . $throwable->getMessage());
        }

        $this->setView('Contact/contact', array_merge([
            'title' => 'Ticket - SwiftlyPark',
            'name' => $_SESSION['user_name'] ?? '',
            'email' => $identity->email(),
            'recentTickets' => $recentTickets,
        ], $flash));
    }

    public function SendSMTP()
    {
        $identity = IdentityContext::current();
        $company = TenantContext::instance()->getCompany();
        $connection = (new Database())->connect();

        $service = new OpenSupportTicket(
            new PdoSupportTicketRepository($connection),
            JobDispatcher::fromConnection($connection),
            hourlyLimit: max(1, (int) (getenv('SUPPORT_TICKET_HOURLY_LIMIT') ?: 5))
        );

        try {
            $ticket = $service->open([
                'user_id' => $identity->userId(),
                'company_id' => $company?->id(),
                'company_name' => $company?->name(),
                'name' => $_SESSION['user_name'] ?? ($_POST['name'] ?? ''),
                'email' => $_POST['email'] ?? $identity->email(),
                'message' => $_POST['message'] ?? '',
                'ip_address' => $identity->ipAddress(),
            ]);

            $_SESSION[self::FLASH_KEY] = [
                'successMessage' => 'Ticket registrado! Você receberá a confirmação por e-mail e nossa equipe já foi avisada.',
                'ticketNumber' => $ticket['ticket_number'],
            ];
        } catch (SupportValidationException $exception) {
            $_SESSION[self::FLASH_KEY] = [
                'errorMessage' => $exception->getMessage(),
                'message' => mb_substr((string) ($_POST['message'] ?? ''), 0, 5000),
            ];
        } catch (Throwable $throwable) {
            error_log('[contact] Falha ao abrir ticket: ' . $throwable->getMessage());
            $_SESSION[self::FLASH_KEY] = [
                'errorMessage' => 'Não foi possível registrar o ticket agora. Tente novamente em instantes.',
                'message' => mb_substr((string) ($_POST['message'] ?? ''), 0, 5000),
            ];
        }

        // Post/Redirect/Get: recarregar a página não reenvia o ticket.
        header('Location: /Contact', true, 303);
        exit;
    }
}

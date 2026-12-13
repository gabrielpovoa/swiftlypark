<?php
namespace App\Controllers;

use App\Security\Csrf;
use App\Security\LoginThrottle;
use App\Security\SessionManager;
use App\Support\Application\SupportAccessService;
use App\Authorization\Repositories\RbacRepository;
use App\Authorization\Services\RolePermissionResolver;
use App\Repositories\TenantRepository;
use Core\Controller;
use App\Models\LoginModel;
use Config\Database;

class LoginController extends Controller
{
    /** Hash bcrypt descartável usado quando o e-mail não existe. */
    private const DUMMY_HASH = '$2y$10$0zj6MQ2Em28tc7uGFreoZ.kauoSwavaYR4eGliRzvek7FXtk22GmS';

    // Mostra a página de login
    public function index() {
        $this->setView('Login/login', [
            'title' => 'Login - SwiftlyPark',
            'message' => 'Por favor, faça login',
            'error' => isset($_GET['revoked'])
                ? 'Seu acesso foi revogado. Entre em contato com o administrador do sistema.'
                : null,
        ], false);
    }

    // Autentica o usuário
    public function authenticate()
    {
        $email = trim((string) ($_POST['email'] ?? ''));
        $password = (string) ($_POST['password'] ?? '');
        $connection = (new Database())->connect();
        $throttle = LoginThrottle::fromEnvironment($connection);
        $throttleKey = LoginThrottle::key($email, (string) ($_SERVER['REMOTE_ADDR'] ?? ''));

        $lockedMinutes = $throttle->lockedForMinutes($throttleKey);
        if ($lockedMinutes > 0) {
            http_response_code(429);
            $this->renderLoginError(sprintf(
                'Muitas tentativas de login. Tente novamente em %d minuto(s).',
                $lockedMinutes
            ));

            return;
        }

        $model = new LoginModel();
        $user = $email !== '' ? $model->getUserByEmail($email) : null;

        // Sempre executa password_verify, mesmo sem usuário, para que o tempo
        // de resposta não revele se o e-mail existe.
        $passwordMatches = password_verify(
            $password,
            is_array($user) ? (string) $user['senha_hash'] : self::DUMMY_HASH
        );

        if (!is_array($user) || !$passwordMatches) {
            $throttle->registerFailure($throttleKey);
            $this->renderLoginError('E-mail ou senha inválidos.');

            return;
        }

        $throttle->clear($throttleKey);

        if ($user['deleted_at'] !== null) {
            $this->renderLoginError('Seu acesso foi revogado. Entre em contato com o administrador do sistema.');

            return;
        }

        if ((int) ($user['password_reset_required'] ?? 0) === 1) {
            session_regenerate_id(true);
            Csrf::rotate();
            $_SESSION['force_password_reset_user_id'] = (int) $user['id_usuario'];
            $_SESSION['force_password_reset_email'] = $user['email'];
            header('Location: /login/password-required');
            exit;
        }

        // Login bem-sucedido: novo ID de sessão e novo token CSRF
        // (impede fixação de sessão e reaproveitamento de token anônimo).
        session_regenerate_id(true);
        Csrf::rotate();

        $_SESSION['user_id']    = $user['id_usuario'];
        $_SESSION['user_email'] = $user['email'];
        $_SESSION['user_name']  = $user['nome'];
        $_SESSION['user_photo'] = $user['photo'] ?? null;

        $company = (new TenantRepository($connection))
            ->findFirstCompanyForUser((int) $user['id_usuario']);
        if ($company !== null) {
            $_SESSION['company_id'] = (int) $company['id'];
        }

        $authorization = (new RolePermissionResolver(
            new RbacRepository($connection)
        ))->resolve(
            (int) $user['id_usuario'],
            $company !== null ? (int) $company['id'] : null
        );
        $_SESSION['permissions'] = $authorization->permissions();
        $_SESSION['role_slugs'] = $authorization->roleSlugs();
        $_SESSION['role_metadata'] = $authorization
            ->roleMetadata()
            ->toArray();

        header('Location: /');
        exit;
    }

    private function renderLoginError(string $error): void
    {
        $this->setView('Login/login', [
            'title' => 'Login - SwiftlyPark',
            'error' => $error,
        ], false);
    }

    public function showPasswordRequired(): void
    {

        if (!isset($_SESSION['force_password_reset_user_id'])) {
            header('Location: /login');
            exit;
        }

        $this->setView('Login/RecoveryPassword', [
            'title' => 'Alterar senha obrigatória - SwiftlyPark',
            'step' => 'reset',
            'csrfToken' => $this->csrfToken(),
            'forcePasswordReset' => true,
            'success' => 'Antes de continuar, defina uma nova senha.',
        ], false);
    }

    public function updateRequiredPassword(): void
    {

        if (!isset($_SESSION['force_password_reset_user_id'])
            || !$this->validCsrf()) {
            header('Location: /login');
            exit;
        }

        $password = (string) ($_POST['new_password'] ?? '');
        $confirmation = (string) ($_POST['confirm_password'] ?? '');

        if (strlen($password) < 12 || $password !== $confirmation) {
            $this->setView('Login/RecoveryPassword', [
                'title' => 'Alterar senha obrigatória - SwiftlyPark',
                'step' => 'reset',
                'csrfToken' => $this->csrfToken(),
                'forcePasswordReset' => true,
                'error' => 'Use ao menos 12 caracteres e confirme a mesma senha.',
            ], false);
            return;
        }

        $connection = (new Database())->connect();
        $statement = $connection->prepare(
            'UPDATE usuario
             SET senha_hash = :password_hash, password_reset_required = 0
             WHERE id_usuario = :user_id'
        );
        $statement->execute([
            'password_hash' => password_hash($password, PASSWORD_DEFAULT),
            'user_id' => (int) $_SESSION['force_password_reset_user_id'],
        ]);

        unset($_SESSION['force_password_reset_user_id'], $_SESSION['force_password_reset_email']);
        session_regenerate_id(true);
        header('Location: /login');
        exit;
    }

    private function csrfToken(): string
    {
        return Csrf::token();
    }

    private function validCsrf(): bool
    {
        return Csrf::verifyRequest();
    }

    // Logout do usuário (somente POST com CSRF; ver routes/web.php)
    public function logout()
    {
        $userId = filter_var($_SESSION['user_id'] ?? null, FILTER_VALIDATE_INT);
        $accessSessionId = filter_var(
            $_SESSION['support_impersonation']['access_session_id'] ?? null,
            FILTER_VALIDATE_INT
        );

        if ($userId !== false && $accessSessionId !== false) {
            try {
                SupportAccessService::fromConnection((new Database())->connect())
                    ->end((int) $accessSessionId, (int) $userId, SupportAccessService::END_LOGOUT);
            } catch (\Throwable $throwable) {
                error_log('[logout] ' . $throwable->getMessage());
            }
        }

        SessionManager::destroy();

        header('Location: /login');
        exit;
    }
}

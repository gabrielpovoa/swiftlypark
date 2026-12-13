<?php

declare(strict_types=1);

require __DIR__ . '/../vendor/autoload.php';

use App\Security\Csrf;
use Core\Router;

function assertCsrf(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

$_SESSION = [];

// --- Token --------------------------------------------------------------------
$token = Csrf::token();
assertCsrf(strlen($token) === 64 && ctype_xdigit($token), 'Token CSRF deve ter 256 bits em hex.');
assertCsrf(Csrf::token() === $token, 'Token CSRF deve ser estável dentro da sessão.');
assertCsrf(Csrf::isValid($token), 'Token válido foi rejeitado.');
assertCsrf(!Csrf::isValid(''), 'Token vazio foi aceito.');
assertCsrf(!Csrf::isValid(null), 'Token ausente foi aceito.');
assertCsrf(!Csrf::isValid(str_repeat('0', 64)), 'Token forjado foi aceito.');
assertCsrf(str_contains(Csrf::field(), 'name="csrf_token"'), 'Campo oculto CSRF inválido.');

$rotated = Csrf::rotate();
assertCsrf($rotated !== $token && !Csrf::isValid($token), 'Rotação deve invalidar o token anterior.');

foreach (['GET', 'HEAD', 'OPTIONS'] as $safe) {
    assertCsrf(!Csrf::requiresVerification($safe), "{$safe} não deveria exigir CSRF.");
}
foreach (['POST', 'PUT', 'PATCH', 'DELETE'] as $unsafe) {
    assertCsrf(Csrf::requiresVerification($unsafe), "{$unsafe} deveria exigir CSRF.");
}

// --- Router: toda rota POST é protegida antes do controller ------------------
function dispatchPost(array $post, array $server = []): array
{
    $executed = false;
    $router = new Router();
    $router->post('api/test', function () use (&$executed): void {
        $executed = true;
    });

    $_SERVER = array_merge(['REQUEST_METHOD' => 'POST', 'HTTP_ACCEPT' => 'application/json'], $server);
    $_GET = ['url' => 'api/test'];
    $_POST = $post;

    ob_start();
    $router->run();
    $body = (string) ob_get_clean();

    return [$executed, http_response_code(), $body];
}

[$executed, $status, $body] = dispatchPost([]);
assertCsrf(!$executed && $status === 419, 'POST sem token chegou ao controller.');
assertCsrf(str_contains($body, 'CSRF_TOKEN_MISMATCH'), 'Resposta JSON de CSRF inválida.');

[$executed] = dispatchPost(['csrf_token' => 'forjado']);
assertCsrf(!$executed, 'POST com token forjado chegou ao controller.');

[$executed] = dispatchPost(['csrf_token' => Csrf::token()]);
assertCsrf($executed, 'POST com token no formulário foi bloqueado.');

[$executed] = dispatchPost([], ['HTTP_X_CSRF_TOKEN' => Csrf::token()]);
assertCsrf($executed, 'POST com token no cabeçalho X-CSRF-Token foi bloqueado.');

// --- Front-end envia o token automaticamente ---------------------------------
$root = dirname(__DIR__);
$head = (string) file_get_contents($root . '/app/Views/partials/head.blade.php');
assertCsrf(
    str_contains($head, 'name="csrf-token"') && str_contains($head, '/js/Csrf.js'),
    'O layout precisa expor o token e carregar Csrf.js.'
);
$js = (string) file_get_contents($root . '/public/js/Csrf.js');
assertCsrf(
    str_contains($js, 'X-CSRF-Token') && str_contains($js, 'HTMLFormElement.prototype.submit'),
    'Csrf.js deve proteger fetch e form.submit().'
);

// --- Todo formulário POST traz o campo CSRF no HTML (funciona sem JS) ---------
foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root . '/app/Views')) as $viewFile) {
    if (!$viewFile->isFile() || !str_ends_with($viewFile->getFilename(), '.blade.php')) {
        continue;
    }
    $source = (string) file_get_contents($viewFile->getPathname());
    preg_match_all('/<form\b[^>]*>(.*?)<\/form>/is', $source, $forms, PREG_SET_ORDER);
    foreach ($forms as $form) {
        if (preg_match('/method\s*=\s*["\']?post/i', $form[0]) === 1
            && !str_contains($form[1], 'csrf_token')
            && !str_contains($form[1], 'Csrf::field')) {
            throw new RuntimeException('Formulário POST sem CSRF em ' . $viewFile->getPathname());
        }
    }
}

// --- Logout deixou de ser GET ------------------------------------------------
$routes = (string) file_get_contents($root . '/routes/web.php');
assertCsrf(
    str_contains($routes, "\$router->post('login/logout'")
        && !preg_match("/get\\('login\\/logout'[^;]+->logout\\(\\)/s", $routes),
    'Logout deve exigir POST.'
);
foreach (['partials/header', '403/403', 'Profile/profile'] as $view) {
    $source = (string) file_get_contents($root . '/app/Views/' . $view . '.blade.php');
    assertCsrf(!str_contains($source, 'href="/login/logout"'), "{$view} ainda usa logout por GET.");
}

// --- Nenhum controller mantém token CSRF próprio -----------------------------
$legacyKeys = ['login_csrf', 'admin_csrf', 'finance_csrf', 'identity_csrf', 'vacancy_checkout_csrf'];
$iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root . '/app'));
foreach ($iterator as $file) {
    if (!$file->isFile() || $file->getExtension() !== 'php') {
        continue;
    }
    $source = (string) file_get_contents($file->getPathname());
    foreach ($legacyKeys as $key) {
        assertCsrf(!str_contains($source, $key), "Token CSRF legado '{$key}' em {$file->getPathname()}.");
    }
}

echo "CSRF protection test passed\n";

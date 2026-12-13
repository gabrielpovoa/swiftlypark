<?php
    namespace Core;

    use App\Security\Csrf;
    use Core\Controller;

    class Router {
        private $routes = [];

        public function get($path, $callback) {
            $this->routes['GET'][$path] = $callback;
        }

        public function post($path, $callback) {
            $this->routes['POST'][$path] = $callback;
        }

        public function run()
        {
            $method = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));
            $path = $_GET['url'] ?? '';

            // Remove barras extras no começo/fim
            $path = trim($path, '/');

            // CSRF é verificado antes de qualquer rota que altera estado:
            // uma rota POST nova fica protegida mesmo que o controller esqueça.
            if (Csrf::requiresVerification($method) && !Csrf::verifyRequest()) {
                $this->rejectCsrf();
                return;
            }

            if (isset($this->routes[$method][$path])) {
                call_user_func($this->routes[$method][$path]);
                return;
            }

            foreach ($this->routes[$method] ?? [] as $route => $callback) {
                if (!str_contains($route, '{')) {
                    continue;
                }

                $patternSource = preg_replace_callback(
                    '/\{([a-zA-Z_][a-zA-Z0-9_]*)\}/',
                    static function (): string {
                        return '___ROUTE_INTEGER___';
                    },
                    $route
                );
                $pattern = str_replace(
                    '___ROUTE_INTEGER___',
                    '([0-9]+)',
                    preg_quote((string) $patternSource, '#')
                );

                if (preg_match('#^' . $pattern . '$#', $path, $matches) !== 1) {
                    continue;
                }

                array_shift($matches);
                call_user_func_array($callback, array_map('intval', $matches));
                return;
            }

            http_response_code(404);
            $controller = new Controller();
            $controller->render404();
        }

        private function rejectCsrf(): void
        {
            http_response_code(419);

            if (self::wantsJson()) {
                header('Content-Type: application/json; charset=UTF-8');
                echo json_encode([
                    'error' => 'Sua sessão expirou ou a requisição não pôde ser validada. Recarregue a página e tente novamente.',
                    'code' => 'CSRF_TOKEN_MISMATCH',
                ]);

                return;
            }

            (new Controller())->renderSessionExpired();
        }

        public static function wantsJson(): bool
        {
            $accept = strtolower((string) ($_SERVER['HTTP_ACCEPT'] ?? ''));
            $contentType = strtolower((string) ($_SERVER['CONTENT_TYPE'] ?? ''));
            $requestedWith = strtolower((string) ($_SERVER['HTTP_X_REQUESTED_WITH'] ?? ''));

            return str_contains($accept, 'application/json')
                || str_contains($contentType, 'application/json')
                || $requestedWith === 'xmlhttprequest'
                || str_starts_with(trim((string) ($_GET['url'] ?? ''), '/'), 'api/');
        }
    }

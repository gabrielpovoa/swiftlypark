<?php
require __DIR__ . '/../vendor/autoload.php';
require_once __DIR__ . '/../config/env.php';
loadEnv(__DIR__ . '/../.env');
date_default_timezone_set("America/Sao_Paulo");

$debug = filter_var(getenv('APP_DEBUG') ?: false, FILTER_VALIDATE_BOOL);
ini_set('display_errors', $debug ? '1' : '0');
ini_set('log_errors', '1');

\App\Security\SecurityHeaders::send();
\App\Security\SessionManager::start();

// Carregar rotas
$router = require __DIR__ . '/../routes/web.php';
$router->run();

<?php
/**
 * Carrega variáveis de um arquivo .env.
 *
 * - Em containers/produção o .env pode não existir: as variáveis já vêm do
 *   ambiente (compose, Kubernetes, CI), então a ausência do arquivo não é erro.
 * - Variáveis já definidas no ambiente real têm precedência sobre o arquivo.
 * - Linhas sem "=" ou com chave inválida são ignoradas.
 */
function loadEnv($path)
{
    if (!is_file($path) || !is_readable($path)) {
        return;
    }

    $lines = file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [];
    foreach ($lines as $line) {
        $line = trim($line);

        if ($line === '' || str_starts_with($line, '#') || !str_contains($line, '=')) {
            continue;
        }

        [$name, $value] = explode('=', $line, 2);
        $name = trim($name);

        if (str_starts_with($name, 'export ')) {
            $name = trim(substr($name, 7));
        }

        if (preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $name) !== 1) {
            continue;
        }

        if (getenv($name) !== false) {
            continue;
        }

        $value = trim($value, " \t\n\r\0\x0B\"'");

        putenv("$name=$value");
        $_ENV[$name] = $value;
        $_SERVER[$name] = $value;
    }
}

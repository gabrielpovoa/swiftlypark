<?php

declare(strict_types=1);

/**
 * Guarda estática contra SQL injection.
 *
 * Falha se, em app/, config/ ou cli/:
 *  1. uma string com interpolação ("... $var ..." ou heredoc) contiver SQL;
 *  2. um superglobal ($_GET, $_POST, $_REQUEST, $_COOKIE, $_SERVER) aparecer
 *     no argumento de ->prepare(), ->query() ou ->exec().
 *
 * Valores dinâmicos devem ir como parâmetros (:nome) do prepared statement;
 * partes estruturais (ORDER BY, LIMIT) devem vir de whitelist ou cast (int).
 */

$root = dirname(__DIR__);
$sqlPattern = '/\b(SELECT|INSERT\s+INTO|UPDATE|DELETE\s+FROM|WHERE|ORDER\s+BY|GROUP\s+BY|LIMIT|VALUES)\b/';
$superglobals = ['$_GET', '$_POST', '$_REQUEST', '$_COOKIE', '$_SERVER', '$_FILES'];
$violations = [];

$files = [];
foreach (['app', 'config', 'cli', 'core', 'bin'] as $directory) {
    $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root . '/' . $directory));
    foreach ($iterator as $file) {
        if ($file->isFile() && str_ends_with($file->getFilename(), '.php')
            && !str_contains($file->getPathname(), '/Views/')) {
            $files[] = $file->getPathname();
        }
    }
}

foreach ($files as $path) {
    $tokens = token_get_all((string) file_get_contents($path));
    $relative = substr($path, strlen($root) + 1);
    $count = count($tokens);

    for ($i = 0; $i < $count; $i++) {
        $token = $tokens[$i];

        // 1. Strings interpoladas contendo SQL.
        $isQuoteStart = $token === '"';
        $isHeredocStart = is_array($token) && $token[0] === T_START_HEREDOC;
        if ($isQuoteStart || $isHeredocStart) {
            $literal = '';
            $hasVariable = false;
            $line = is_array($token) ? $token[2] : null;
            for ($j = $i + 1; $j < $count; $j++) {
                $inner = $tokens[$j];
                if (($isQuoteStart && $inner === '"') || (is_array($inner) && $inner[0] === T_END_HEREDOC)) {
                    break;
                }
                if (is_array($inner)) {
                    $line ??= $inner[2];
                    if ($inner[0] === T_ENCAPSED_AND_WHITESPACE) {
                        $literal .= $inner[1];
                    } elseif (in_array($inner[0], [T_VARIABLE, T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES], true)) {
                        $hasVariable = true;
                    }
                }
            }
            if ($hasVariable && preg_match($sqlPattern, $literal) === 1) {
                $violations[] = sprintf('%s:%s SQL montado com interpolação de variável', $relative, $line ?? '?');
            }
            $i = $j;
            continue;
        }

        // 2. Superglobais dentro de ->prepare()/->query()/->exec().
        if (!is_array($token) || $token[0] !== T_OBJECT_OPERATOR) {
            continue;
        }
        $name = $tokens[$i + 1] ?? null;
        if (!is_array($name) || !in_array(strtolower($name[1]), ['prepare', 'query', 'exec'], true)
            || ($tokens[$i + 2] ?? null) !== '(') {
            continue;
        }

        $depth = 0;
        for ($j = $i + 2; $j < $count; $j++) {
            $inner = $tokens[$j];
            if ($inner === '(') {
                $depth++;
            } elseif ($inner === ')') {
                $depth--;
                if ($depth === 0) {
                    break;
                }
            } elseif ($depth === 1 && $inner === ',') {
                break; // só o primeiro argumento (o SQL) importa
            } elseif (is_array($inner) && $inner[0] === T_VARIABLE && in_array($inner[1], $superglobals, true)) {
                $violations[] = sprintf('%s:%d entrada do usuário (%s) usada direto no SQL', $relative, $inner[2], $inner[1]);
            }
        }
    }
}

if ($violations !== []) {
    throw new RuntimeException("Possível SQL injection:\n - " . implode("\n - ", $violations));
}

// Conexão: prepared statements reais e sem múltiplas instruções por chamada.
$database = (string) file_get_contents($root . '/config/Database.php');
foreach (['PDO::ATTR_EMULATE_PREPARES => false', 'ATTR_MULTI_STATEMENTS'] as $marker) {
    if (!str_contains($database, $marker)) {
        throw new RuntimeException("Configuração PDO insegura: falta {$marker}.");
    }
}
if (str_contains($database, 'die(')) {
    throw new RuntimeException('Erros de conexão não podem ser exibidos ao usuário.');
}

echo "SQL injection guard test passed\n";

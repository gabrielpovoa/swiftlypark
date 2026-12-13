<?php

declare(strict_types=1);

namespace App\Security;

/**
 * Proteção CSRF baseada em token sincronizado por sessão.
 *
 * Um único token por sessão é aceito no campo `csrf_token` (formulários)
 * ou no cabeçalho `X-CSRF-Token` (fetch/AJAX). A validação é aplicada pelo
 * Router a toda requisição que altera estado, então nenhuma rota POST nova
 * fica desprotegida por esquecimento.
 */
final class Csrf
{
    public const FIELD = 'csrf_token';
    public const HEADER = 'HTTP_X_CSRF_TOKEN';
    private const SESSION_KEY = '_csrf_token';

    /** Métodos que nunca alteram estado e, portanto, não exigem token. */
    private const SAFE_METHODS = ['GET', 'HEAD', 'OPTIONS'];

    public static function token(): string
    {
        SessionManager::start();

        $token = $_SESSION[self::SESSION_KEY] ?? null;
        if (!is_string($token) || strlen($token) !== 64) {
            $token = bin2hex(random_bytes(32));
            $_SESSION[self::SESSION_KEY] = $token;
        }

        return $token;
    }

    /**
     * Gera um novo token. Use após login/logout para impedir reutilização.
     */
    public static function rotate(): string
    {
        SessionManager::start();
        unset($_SESSION[self::SESSION_KEY]);

        return self::token();
    }

    public static function isValid(?string $submitted): bool
    {
        $expected = $_SESSION[self::SESSION_KEY] ?? null;

        return is_string($expected)
            && is_string($submitted)
            && $submitted !== ''
            && hash_equals($expected, $submitted);
    }

    public static function requiresVerification(string $method): bool
    {
        return !in_array(strtoupper($method), self::SAFE_METHODS, true);
    }

    public static function tokenFromRequest(): ?string
    {
        $header = $_SERVER[self::HEADER] ?? null;
        if (is_string($header) && $header !== '') {
            return $header;
        }

        $field = $_POST[self::FIELD] ?? null;

        return is_string($field) ? $field : null;
    }

    public static function verifyRequest(): bool
    {
        return self::isValid(self::tokenFromRequest());
    }

    /**
     * Campo oculto pronto para formulários (já escapado).
     */
    public static function field(): string
    {
        return sprintf(
            '<input type="hidden" name="%s" value="%s">',
            self::FIELD,
            htmlspecialchars(self::token(), ENT_QUOTES, 'UTF-8')
        );
    }
}

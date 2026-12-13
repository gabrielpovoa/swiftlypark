<?php

declare(strict_types=1);

namespace App\Exceptions;

use RuntimeException;

/**
 * A sessão de suporte do Super-Admin expirou, foi encerrada ou não é mais
 * válida. O contexto da empresa já foi limpo; a rota deve levar o usuário
 * de volta ao contexto global.
 */
final class SupportSessionExpiredException extends RuntimeException
{
}

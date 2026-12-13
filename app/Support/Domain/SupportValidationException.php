<?php

declare(strict_types=1);

namespace App\Support\Domain;

use DomainException;

/**
 * Erro de validação com mensagem segura para exibir ao usuário.
 */
final class SupportValidationException extends DomainException
{
}

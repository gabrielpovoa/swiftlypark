<?php

declare(strict_types=1);

namespace App\Shared\Application;

use RuntimeException;

/**
 * Erro que não se resolve com nova tentativa (ex.: destinatário inválido,
 * payload corrompido). O worker marca o job como FAILED imediatamente.
 */
final class PermanentJobFailure extends RuntimeException
{
}

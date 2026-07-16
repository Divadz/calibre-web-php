<?php

declare(strict_types=1);

namespace App\Conversion;

use RuntimeException;

/** Échec d'une conversion de format (moteur indisponible, sortie invalide, erreur distante...). */
final class ConversionException extends RuntimeException
{
}

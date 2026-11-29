<?php

namespace App\Exceptions;

use RuntimeException;

/**
 * Règle métier non respectée : le message est destiné à l'utilisateur.
 */
class CaisseException extends RuntimeException
{
}

<?php

namespace App\Comptes;

use RuntimeException;

/** Secret de configuration absent, faible ou réutilisé (message sans la valeur). */
final class SecretInvalide extends RuntimeException
{
}

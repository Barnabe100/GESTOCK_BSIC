<?php

namespace App\Sauvegardes;

use RuntimeException;

/**
 * Refus ou échec du module de sauvegarde. Le message est destiné à
 * l'exploitant : il ne contient jamais de secret (mot de passe, clé).
 */
class SauvegardeException extends RuntimeException
{
}

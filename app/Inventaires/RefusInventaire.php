<?php

namespace App\Inventaires;

use RuntimeException;

/**
 * Refus métier d'une opération d'inventaire (état, période, exclusivité,
 * contrôle de cohérence). Le message est destiné à l'utilisateur ; aucune
 * écriture n'a eu lieu (transaction annulée).
 */
class RefusInventaire extends RuntimeException
{
    /** @param list<string> $details */
    public function __construct(string $message, public readonly array $details = [])
    {
        parent::__construct($message);
    }
}

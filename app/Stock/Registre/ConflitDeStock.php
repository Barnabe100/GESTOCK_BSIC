<?php

namespace App\Stock\Registre;

/**
 * Le stock disponible relu sous verrou n'est pas celui attendu par l'appelant
 * (comparaison-écriture refusée) : il a changé depuis le contrôle de
 * l'appelant. Aucune écriture.
 */
final class ConflitDeStock extends ErreurRegistreStock
{
    public function __construct(
        public readonly int $articleId,
        public readonly int $attendu,
        public readonly int $constate,
    ) {
        parent::__construct(sprintf('Stock disponible de l’article %d modifié : %d attendu, %d constaté.', $articleId, $attendu, $constate));
    }
}

<?php

namespace App\Stock\Registre;

/**
 * État d'un article relu SOUS VERROU (lectures à jour, jamais une image de
 * lecture antérieure au verrouillage).
 *
 * - registre : stock initial + variation signée de tous les mouvements ;
 * - projection : stock disponible ;
 * - écart : projection − registre (écart historique, conservé jusqu'à un
 *   inventaire).
 */
final class EtatStock
{
    public function __construct(
        public readonly int $articleId,
        public readonly int $stockInitial,
        public readonly int $projection,
        public readonly int $registre,
        public readonly ?int $dernierMouvementId,
        public readonly bool $aDesMouvements,
    ) {
    }

    public function ecart(): int
    {
        return $this->projection - $this->registre;
    }

    public function estCoherent(): bool
    {
        return $this->ecart() === 0;
    }
}

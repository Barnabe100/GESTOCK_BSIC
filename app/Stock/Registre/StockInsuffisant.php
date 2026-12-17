<?php

namespace App\Stock\Registre;

/** Stock disponible insuffisant pour une sortie ou une mise au rebut (aucune écriture). */
final class StockInsuffisant extends ErreurRegistreStock
{
    public function __construct(
        public readonly int $articleId,
        public readonly string $libelle,
        public readonly int $disponible,
        public readonly int $demande,
    ) {
        parent::__construct(sprintf('Stock insuffisant pour « %s » : %d disponible(s), %d demandé(s).', $libelle, $disponible, $demande));
    }
}

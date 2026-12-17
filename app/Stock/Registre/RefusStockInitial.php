<?php

namespace App\Stock\Registre;

/**
 * Refus d'une écriture du stock initial (règles H2b et régularisation). La
 * raison est un code stable ; l'appelant la traduit dans son message existant.
 */
final class RefusStockInitial extends ErreurRegistreStock
{
    /** Nouvelle valeur négative. */
    public const NEGATIF = 'negatif';

    /** Stock initial actuel négatif : seule la régularisation tracée peut le corriger. */
    public const NEGATIF_EXISTANT = 'negatif_existant';

    /** L'article a déjà des mouvements : correction par inventaire uniquement. */
    public const MOUVEMENTS = 'mouvements';

    /** Stock disponible différent du stock initial actuel : aucun réalignement automatique. */
    public const DIVERGENCE = 'divergence';

    /** Régularisation demandée alors que le stock initial n'est pas négatif. */
    public const PAS_NEGATIF = 'pas_negatif';

    public function __construct(
        public readonly string $raison,
        public readonly int $articleId,
        public readonly int $stockInitial,
        public readonly int $stockDisponible,
    ) {
        parent::__construct(sprintf('Stock initial de l’article %d refusé (%s).', $articleId, $raison));
    }
}

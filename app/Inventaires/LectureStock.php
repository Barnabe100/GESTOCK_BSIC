<?php

namespace App\Inventaires;

use App\Models\Article;
use Illuminate\Support\Facades\DB;

/**
 * Lecture des deux formes du stock d'un article (rapport H1) :
 * - registre : stock initial + entrées − sorties − rebuts ± ajustements
 *   d'inventaire (sens renseigné), sur TOUS les mouvements enregistrés ;
 *   les anciens ajustements sans sens restent sans effet (comme dans les états) ;
 * - projection : articles.stock_disponible (stock opérationnel).
 *
 * Aucune écriture. Pour un instantané fiable, l'appelant verrouille l'article
 * (lockForUpdate) dans sa transaction : toutes les écritures de stock
 * (livraison, réception, rebut, validation d'inventaire) le verrouillent aussi.
 */
class LectureStock
{
    /** Expression SQL de la variation signée d'un mouvement. */
    public const VARIATION_SQL = "CASE WHEN type = 'ENTREE' THEN quantite WHEN type IN ('SORTIE','REBUT') THEN -quantite "
        ."WHEN type = 'AJUSTEMENT' AND sens = '+' THEN quantite WHEN type = 'AJUSTEMENT' AND sens = '-' THEN -quantite ELSE 0 END";

    /**
     * État d'un article (déjà chargé, idéalement verrouillé).
     *
     * @return array{registre: int, projection: int, dernier_mouvement_id: ?int}
     */
    public function etat(Article $article): array
    {
        $agregat = DB::table('mouvement_stocks')->where('article_id', $article->id)
            ->selectRaw('COALESCE(SUM('.self::VARIATION_SQL.'), 0) AS variation, MAX(id) AS dernier')
            ->first();

        return [
            'registre' => (int) $article->stock_initial + (int) $agregat->variation,
            'projection' => (int) $article->stock_disponible,
            'dernier_mouvement_id' => $agregat->dernier === null ? null : (int) $agregat->dernier,
        ];
    }

    /**
     * Registre de plusieurs articles (affichage, constitution).
     *
     * @param  iterable<int>  $articleIds
     * @return array<int, int> article_id => registre
     */
    public function registres(iterable $articleIds): array
    {
        $ids = collect($articleIds)->map(fn ($id) => (int) $id)->unique()->values();
        if ($ids->isEmpty()) {
            return [];
        }

        $variations = DB::table('mouvement_stocks')->whereIn('article_id', $ids)
            ->groupBy('article_id')
            ->selectRaw('article_id, SUM('.self::VARIATION_SQL.') AS variation')
            ->pluck('variation', 'article_id');

        return Article::whereIn('id', $ids)->pluck('stock_initial', 'id')
            ->map(fn ($initial, $id) => (int) $initial + (int) ($variations[$id] ?? 0))
            ->all();
    }

    /** Variation signée des mouvements enregistrés après un mouvement de référence. */
    public function variationApres(int $articleId, ?int $mouvementId): int
    {
        return (int) DB::table('mouvement_stocks')->where('article_id', $articleId)
            ->when($mouvementId !== null, fn ($q) => $q->where('id', '>', $mouvementId))
            ->selectRaw('COALESCE(SUM('.self::VARIATION_SQL.'), 0) AS variation')
            ->value('variation');
    }

    /** Nombre de mouvements enregistrés après un mouvement de référence. */
    public function mouvementsApres(int $articleId, ?int $mouvementId): int
    {
        return DB::table('mouvement_stocks')->where('article_id', $articleId)
            ->when($mouvementId !== null, fn ($q) => $q->where('id', '>', $mouvementId))
            ->count();
    }
}

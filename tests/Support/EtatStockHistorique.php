<?php

namespace Tests\Support;

use App\Models\Article;
use App\Models\MouvementStock;
use App\Stock\CoutStockInitial;
use App\Stock\Protection\GardeEcrituresStock;
use Illuminate\Support\Facades\DB;

/**
 * H2d : mise en place d'un ÉTAT DE STOCK DE DÉPART dans les tests (données
 * antérieures au registre, reprise de données, écart historique, ancien
 * mouvement sans origine…), que les modèles Article et MouvementStock
 * refusent désormais d'écrire directement.
 *
 * - Réservé aux jeux d'essai : il ne remplace jamais l'opération testée, qui
 *   passe par ses chemins réels (écrans, services, RegistreStock).
 * - Il écrit volontairement par le constructeur de requêtes de base
 *   (DB::table), que les protections Eloquent de H2d ne couvrent pas (limite
 *   documentée dans le rapport H2d, à traiter en H2e). Aucun contournement
 *   n'est ajouté au code de l'application.
 * - Le modèle renvoyé est celui que renvoyait l'écriture Eloquent d'origine
 *   (mêmes attributs, état « propre »), pour que les tests restent inchangés.
 */
final class EtatStockHistorique
{
    /** Remplace Article::create($attributs) d'un jeu d'essai (le coût, non remplissable, reste ignoré comme avant). */
    public static function article(array $attributs): Article
    {
        $article = Article::create(self::sansStock($attributs, GardeEcrituresStock::COLONNES_STOCK));

        return self::poser($article, self::valeurs($attributs, GardeEcrituresStock::COLONNES_STOCK));
    }

    /** Remplace Article::factory()->create($attributs) d'un jeu d'essai (la fabrique écrit aussi le coût). */
    public static function fabrique(array $attributs = []): Article
    {
        $sensibles = [...GardeEcrituresStock::COLONNES_STOCK, ...GardeEcrituresStock::COLONNES_COUT];
        $article = Article::factory()->create(self::sansStock($attributs, $sensibles));

        return self::poser($article, self::valeurs($attributs, $sensibles));
    }

    /**
     * Remplace une écriture directe des quantités ou du coût d'un article
     * existant ($article->update([...]), forceFill()->save()…) : écart
     * historique, stock initial négatif ancien, coût déjà figé…
     *
     * @param  array<string, mixed>  $valeurs
     */
    public static function poser(Article $article, array $valeurs): Article
    {
        if ($valeurs !== []) {
            DB::table('articles')->where('id', $article->id)->update($valeurs);
            $article->setRawAttributes(array_merge($article->getAttributes(), $valeurs), true);
        }

        return $article;
    }

    /**
     * Remplace Article::whereKey($id)->update([...]) d'un jeu d'essai (écart
     * historique posé par requête, sans modèle chargé).
     *
     * @param  array<string, mixed>  $valeurs
     */
    public static function ecrire(int $articleId, array $valeurs): void
    {
        DB::table('articles')->where('id', $articleId)->update($valeurs);
    }

    /**
     * Remplace Article::whereKey($id)->increment('stock_disponible', $n) (ou
     * decrement avec une variation négative) d'un jeu d'essai.
     */
    public static function deplacerDisponible(int $articleId, int $variation): void
    {
        DB::table('articles')->where('id', $articleId)->increment('stock_disponible', $variation);
    }

    /**
     * Remplace MouvementStock::create($attributs) d'un jeu d'essai : mêmes
     * attributs remplissables, mêmes horodatages, et même gel du coût du stock
     * initial au premier mouvement (CoutStockInitial::figerAuPremierMouvement,
     * appelé comme par le crochet `creating`).
     */
    public static function mouvement(array $attributs): MouvementStock
    {
        $mouvement = (new MouvementStock())->fill($attributs);
        $maintenant = $mouvement->freshTimestampString();
        $mouvement->setCreatedAt($maintenant)->setUpdatedAt($maintenant);

        if ($mouvement->article_id !== null) {
            CoutStockInitial::figerAuPremierMouvement((int) $mouvement->article_id);
        }

        $id = DB::table('mouvement_stocks')->insertGetId($mouvement->getAttributes());
        $mouvement->setAttribute($mouvement->getKeyName(), $id);
        $mouvement->exists = true;
        $mouvement->wasRecentlyCreated = true;
        $mouvement->syncOriginal();

        return $mouvement;
    }

    /**
     * Valeurs sensibles renseignées (non nulles) des attributs d'origine.
     *
     * @param  list<string>  $sensibles
     */
    private static function valeurs(array $attributs, array $sensibles): array
    {
        return array_filter(array_intersect_key($attributs, array_flip($sensibles)), fn ($v) => $v !== null);
    }

    /**
     * Attributs de création sans valeur sensible non nulle : les quantités
     * passent à 0 (la clé est conservée, comme pour l'horodatage du premier
     * paramétrage), le coût est retiré.
     *
     * @param  list<string>  $sensibles
     */
    private static function sansStock(array $attributs, array $sensibles): array
    {
        foreach ($sensibles as $colonne) {
            if (! array_key_exists($colonne, $attributs) || $attributs[$colonne] === null) {
                continue;
            }
            if (in_array($colonne, GardeEcrituresStock::COLONNES_STOCK, true)) {
                $attributs[$colonne] = 0;
            } else {
                unset($attributs[$colonne]);
            }
        }

        return $attributs;
    }
}

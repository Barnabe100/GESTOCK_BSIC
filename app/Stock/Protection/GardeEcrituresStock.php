<?php

namespace App\Stock\Protection;

use App\Models\Article;
use App\Models\MouvementStock;
use App\Stock\CoutStockInitial;
use App\Stock\RegistreStock;
use Illuminate\Contracts\Database\Query\Expression;
use Illuminate\Database\Eloquent\Builder;

/**
 * H2d : règles des protections applicatives (Eloquent) des données de stock.
 *
 * Elles sont appliquées par les constructeurs de requêtes des modèles
 * (RequeteArticle, RequeteMouvementStock), point de passage commun de toutes
 * les écritures Eloquent : save(), saveQuietly(), update(), create(),
 * forceCreate(), insert(), delete(), destroy(), mises à jour et suppressions
 * en masse, increment()… y compris quand les événements sont désactivés.
 * Les événements des modèles appliquent les mêmes règles plus tôt (avant les
 * autres crochets), pour un refus sans effet de bord.
 *
 * Données protégées :
 * - articles.stock_initial et articles.stock_disponible : écrits par
 *   RegistreStock seul, sous une autorisation à usage unique ; une création
 *   d'article n'en accepte que la valeur 0 (ou l'absence de valeur) ;
 * - articles.cout_stock_initial et articles.cout_stock_initial_fige_le
 *   (valorisation du stock initial, R-03) : écrits par CoutStockInitial seul
 *   (gel au premier mouvement, gel au paramétrage, correction exceptionnelle) ;
 * - mouvement_stocks : création par RegistreStock seul ; aucune modification
 *   ni suppression (journal immuable) ;
 * - suppression d'un article qui a des mouvements : refusée (la clé étrangère
 *   ON DELETE CASCADE effacerait le journal).
 *
 * Hors périmètre (H2e) : le constructeur de requêtes de base (DB::table,
 * toBase(), getQuery()), le SQL brut et les cascades SQL ne passent pas par
 * ces gardes.
 */
final class GardeEcrituresStock
{
    public const TABLE_ARTICLES = 'articles';

    public const TABLE_MOUVEMENTS = 'mouvement_stocks';

    /** Quantités : écrites par RegistreStock seul. */
    public const COLONNES_STOCK = ['stock_initial', 'stock_disponible'];

    /** Valorisation du stock initial : écrite par CoutStockInitial seul. */
    public const COLONNES_COUT = ['cout_stock_initial', 'cout_stock_initial_fige_le'];

    /** Noms complets d'abord : `cout_stock_initial_fige_le` avant `cout_stock_initial`. */
    private const MOTIF_SENSIBLE = '/(?<![a-z0-9_])(cout_stock_initial_fige_le|cout_stock_initial|stock_initial|stock_disponible)(?![a-z0-9_])/';

    /* ------------------------------------------------------------------
     | Articles
     * ------------------------------------------------------------------ */

    /**
     * Mise à jour d'articles (update, increment, decrement, save d'un article
     * existant…). Colonnes non sensibles : libre. Quantités : autorisation
     * RegistreStock consommée. Coût du stock initial : autorisation
     * CoutStockInitial consommée. Les deux familles ensemble : refus.
     *
     * @param  array<int, mixed>  $colonnes
     */
    public static function miseAJourArticles(Builder $requete, array $colonnes): void
    {
        $sensibles = self::sensibles($colonnes, $requete);
        if ($sensibles === []) {
            return;
        }

        $stock = array_values(array_intersect($sensibles, self::COLONNES_STOCK));
        $cout = array_values(array_intersect($sensibles, self::COLONNES_COUT));
        $connexion = $requete->getConnection()->getName();
        $article = self::articleCible($requete);

        if ($cout === [] && RegistreStock::consommerAutorisation($connexion, self::TABLE_ARTICLES, AutorisationEcriture::MISE_A_JOUR, $article, $stock)) {
            return;
        }
        if ($stock === [] && CoutStockInitial::consommerAutorisation($connexion, self::TABLE_ARTICLES, AutorisationEcriture::MISE_A_JOUR, $article, $cout)) {
            return;
        }

        throw new EcritureStockInterdite(self::messageArticle($stock, $cout));
    }

    /**
     * Insertion d'articles (create, forceCreate, insert…) : quantités nulles
     * (0 ou absentes) et coût du stock initial absent. Aucune autorisation ne
     * permet de créer un article avec du stock : le stock initial se définit
     * ensuite par RegistreStock (paramétrage).
     *
     * @param  array<mixed>  $valeurs  une ligne ou une liste de lignes
     */
    public static function insertionArticles(array $valeurs): void
    {
        foreach (self::lignes($valeurs) as $ligne) {
            foreach ($ligne as $colonne => $valeur) {
                foreach (self::sensibles([$colonne]) as $sensible) {
                    $nulle = in_array($sensible, self::COLONNES_STOCK, true)
                        ? $valeur === null || (is_numeric($valeur) && (float) $valeur === 0.0)
                        : $valeur === null;
                    if (! $nulle) {
                        throw new EcritureStockInterdite(in_array($sensible, self::COLONNES_STOCK, true)
                            ? "Création d’article refusée : {$sensible} vaut 0 à la création ; le stock initial se paramètre ensuite par RegistreStock."
                            : "Création d’article refusée : {$sensible} n’est écrit que par CoutStockInitial (gel ou correction exceptionnelle).");
                    }
                }
            }
        }
    }

    /**
     * Écriture d'articles dont les valeurs ne sont pas contrôlables (insertion
     * depuis une sous-requête, upsert, updateOrInsert) : aucune colonne
     * sensible admise.
     *
     * @param  array<int, mixed>  $colonnes
     */
    public static function sansColonneSensible(array $colonnes, string $operation): void
    {
        $sensibles = self::sensibles($colonnes);
        if ($sensibles !== []) {
            throw new EcritureStockInterdite("Écriture d’articles refusée ({$operation}) : ".implode(', ', $sensibles).' ne s’écrivent que par RegistreStock ou CoutStockInitial.');
        }
    }

    /** Suppression d'articles : refusée si l'un d'eux a des mouvements (la cascade SQL effacerait le journal). */
    public static function suppressionArticles(Builder $requete): void
    {
        $ids = (clone $requete)->pluck($requete->getModel()->getQualifiedKeyName())->all();
        if ($ids !== [] && MouvementStock::query()->whereIn('article_id', $ids)->exists()) {
            throw new EcritureStockInterdite('Suppression d’article refusée : l’article a des mouvements de stock (leur journal serait effacé par la suppression en cascade).');
        }
    }

    /**
     * Événement `saving` d'un article (après les gardes existantes, dont les
     * messages sont conservés) : même règle que le constructeur de requêtes,
     * avant l'écriture. Un article existant n'écrit jamais ses quantités par
     * le modèle : RegistreStock les écrit par requête.
     */
    public static function enregistrementArticle(Article $article): void
    {
        if (! $article->exists) {
            self::insertionArticles([$article->getAttributes()]);

            return;
        }

        $sensibles = self::sensibles(array_keys($article->getDirty()));
        $stock = array_values(array_intersect($sensibles, self::COLONNES_STOCK));
        $cout = array_values(array_intersect($sensibles, self::COLONNES_COUT));
        if ($stock === [] && $cout === []) {
            return;
        }
        // Le coût ne s'écrit par le modèle que dans une correction exceptionnelle
        // (CoutStockInitial::corriger) ; les gels écrivent par requête.
        if ($stock === [] && CoutStockInitial::correctionAutorisee($article)) {
            return;
        }

        throw new EcritureStockInterdite(self::messageArticle($stock, $cout));
    }

    /* ------------------------------------------------------------------
     | Mouvements de stock
     * ------------------------------------------------------------------ */

    /**
     * Insertion d'un mouvement (create, forceCreate, new + save…) : une seule
     * ligne, sous l'autorisation RegistreStock de cet article, consommée.
     *
     * @param  array<mixed>  $valeurs
     */
    public static function insertionMouvement(Builder $requete, array $valeurs): void
    {
        $lignes = self::lignes($valeurs);
        $article = count($lignes) === 1 && is_numeric($lignes[0]['article_id'] ?? null) ? (int) $lignes[0]['article_id'] : null;

        if (! RegistreStock::consommerAutorisation($requete->getConnection()->getName(), self::TABLE_MOUVEMENTS, AutorisationEcriture::INSERTION, $article)) {
            self::refuserCreationMouvement();
        }
    }

    /** Événement `creating` d'un mouvement, avant tout autre crochet (gel du coût) : autorisation RegistreStock ouverte pour cet article. */
    public static function creationMouvement(MouvementStock $mouvement): void
    {
        $article = is_numeric($mouvement->article_id) ? (int) $mouvement->article_id : null;
        if (! RegistreStock::autorisationOuverte($mouvement->getConnection()->getName(), self::TABLE_MOUVEMENTS, AutorisationEcriture::INSERTION, $article)) {
            self::refuserCreationMouvement();
        }
    }

    public static function refuserCreationMouvement(): never
    {
        throw new EcritureStockInterdite('Création directe d’un mouvement de stock refusée : les mouvements ne sont créés que par RegistreStock.');
    }

    /** Modification ou suppression d'un mouvement : toujours refusée (journal immuable ; une correction est un nouveau mouvement tracé). */
    public static function refuserMouvementImmuable(string $operation): never
    {
        throw new EcritureStockInterdite("Un mouvement de stock est immuable : {$operation} refusée. Une correction passe par une nouvelle opération de stock tracée (inventaire).");
    }

    /* ------------------------------------------------------------------
     | Outils
     * ------------------------------------------------------------------ */

    /**
     * Colonnes sensibles désignées par une liste de colonnes (noms simples,
     * qualifiés, entre guillemets obliques, ou expressions brutes).
     *
     * @param  array<int, mixed>  $colonnes
     * @return list<string>
     */
    public static function sensibles(array $colonnes, ?Builder $requete = null): array
    {
        $trouvees = [];
        foreach ($colonnes as $colonne) {
            if ($colonne instanceof Expression) {
                $colonne = $requete !== null ? $colonne->getValue($requete->getQuery()->getGrammar()) : '';
            }
            if (preg_match_all(self::MOTIF_SENSIBLE, strtolower((string) $colonne), $m)) {
                array_push($trouvees, ...$m[1]);
            }
        }

        return array_values(array_unique($trouvees));
    }

    /**
     * Article unique visé par la requête : une condition `id = valeur` au
     * premier niveau, toutes les conditions jointes par AND, sans jointure.
     * Sinon null (aucune autorisation ne couvre une écriture de masse).
     */
    private static function articleCible(Builder $requete): ?int
    {
        $base = $requete->getQuery();
        if (! empty($base->joins)) {
            return null;
        }

        $cles = [$requete->getModel()->getKeyName(), $requete->getModel()->getQualifiedKeyName()];
        $id = null;
        foreach ($base->wheres as $condition) {
            if (($condition['boolean'] ?? 'and') !== 'and') {
                return null;
            }
            if ($id === null && ($condition['type'] ?? null) === 'Basic' && ($condition['operator'] ?? null) === '='
                && in_array($condition['column'] ?? null, $cles, true) && is_numeric($condition['value'] ?? null)) {
                $id = (int) $condition['value'];
            }
        }

        return $id;
    }

    /**
     * @param  array<mixed>  $valeurs
     * @return list<array<string, mixed>>
     */
    private static function lignes(array $valeurs): array
    {
        if ($valeurs === []) {
            return [];
        }

        return is_array(reset($valeurs)) ? array_values($valeurs) : [$valeurs];
    }

    /**
     * @param  list<string>  $stock
     * @param  list<string>  $cout
     */
    private static function messageArticle(array $stock, array $cout): string
    {
        if ($stock !== []) {
            return 'Écriture directe du stock refusée ('.implode(', ', $stock).') : les quantités ne changent que par RegistreStock (réception, livraison, mise au rebut, inventaire, paramétrage ou régularisation du stock initial).';
        }

        return 'Écriture directe du coût du stock initial refusée ('.implode(', ', $cout).') : seul CoutStockInitial le fige ou le corrige (correction exceptionnelle).';
    }
}

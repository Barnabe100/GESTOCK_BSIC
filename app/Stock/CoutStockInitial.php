<?php

namespace App\Stock;

use App\Models\Article;
use App\Models\CorrectionCoutStockInitial;
use App\Models\MouvementStock;
use App\Models\User;
use App\Stock\Protection\AutorisationEcriture;
use App\Stock\Protection\DetientUneAutorisationEcriture;
use App\Stock\Protection\GardeEcrituresStock;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Décision R-03 : coût de valorisation du stock initial, distinct du prix
 * actuel de la fiche article.
 *
 * - Tant qu'aucun mouvement n'existe, le stock initial n'a jamais été valorisé
 *   dans un état : son coût est provisoirement le prix de la fiche.
 * - Au premier mouvement de stock, ce prix est figé dans
 *   `cout_stock_initial` ; modifier ensuite le prix de la fiche ne change plus
 *   la valorisation historique (aucune sortie n'est recalculée au prix actuel).
 * - Un stock initial déclaré après des mouvements (paramétrage tardif) est
 *   figé au prix déclaré à ce moment.
 * - Après le gel, seule une correction exceptionnelle est possible :
 *   permission dédiée, motif obligatoire, journal (CorrectionCoutStockInitial).
 * - Un article qui avait déjà des mouvements avant cette règle n'a pas de coût
 *   historique certain : il est « à régulariser », sans valeur inventée.
 *
 * H2d : le modèle Article refuse toute écriture de `cout_stock_initial` et
 * `cout_stock_initial_fige_le` qui ne porte pas l'autorisation à usage unique
 * ouverte ici (gel au premier mouvement, gel au paramétrage, correction).
 */
final class CoutStockInitial
{
    use DetientUneAutorisationEcriture;

    public const PERMISSION = 'corriger-cout-stock-initial';

    public const SANS_OBJET = 'sans_objet';

    public const PROVISOIRE = 'provisoire';

    public const FIGE = 'fige';

    public const A_REGULARISER = 'a_regulariser';

    public const MOTIF_MINIMUM = 10;

    /**
     * H2d (D-5) : nature de l'autorisation d'écriture du coût. Un gel
     * (premier mouvement, paramétrage tardif) n'écrit que par requête
     * conditionnelle `whereNull('cout_stock_initial_fige_le')` ; seule une
     * correction exceptionnelle peut modifier un coût déjà figé.
     */
    public const AUTORISATION_GEL = 'gel';

    public const AUTORISATION_CORRECTION = 'correction';

    /**
     * Correction exceptionnelle en cours pour CET article (seule voie de
     * modification d'un coût figé, et seule écriture du coût par le modèle) :
     * autorisation de nature « correction » ouverte par corriger(), couvrant
     * les colonnes de coût modifiées. Remplace l'ancien drapeau statique
     * global `correctionEnCours` (H2d, D-5).
     */
    public static function correctionAutorisee(Article $article): bool
    {
        $colonnes = array_values(array_intersect(GardeEcrituresStock::COLONNES_COUT, array_keys($article->getDirty())));

        return self::autorisationOuverte($article->getConnection()->getName(), GardeEcrituresStock::TABLE_ARTICLES,
            AutorisationEcriture::MISE_A_JOUR, (int) $article->getKey(), $colonnes, self::AUTORISATION_CORRECTION);
    }

    /** Statut du coût du stock initial d'un article. */
    public static function statut(Article $article, ?bool $aDesMouvements = null): string
    {
        if ($article->cout_stock_initial_fige_le !== null) {
            return self::FIGE;
        }
        if ((int) ($article->stock_initial ?? 0) <= 0) {
            return self::SANS_OBJET;
        }
        $aDesMouvements ??= MouvementStock::where('article_id', $article->id)->exists();

        return $aDesMouvements ? self::A_REGULARISER : self::PROVISOIRE;
    }

    /**
     * Coût d'ouverture utilisé par la valorisation et cause d'indétermination.
     *
     * @return array{0: ?float, 1: ?string} [coût, cause si null]
     */
    public static function ouverture(Article $article, bool $aDesMouvements): array
    {
        if ((int) ($article->stock_initial ?? 0) <= 0 && $article->cout_stock_initial_fige_le === null) {
            return [null, null];
        }

        return match (self::statut($article, $aDesMouvements)) {
            self::FIGE => $article->cout_stock_initial !== null
                ? [(float) $article->cout_stock_initial, null]
                : [null, 'stock_initial_sans_prix'],
            self::PROVISOIRE => $article->prix_unitaire !== null
                ? [(float) $article->prix_unitaire, null]
                : [null, 'stock_initial_sans_prix'],
            self::A_REGULARISER => [null, 'cout_initial_a_regulariser'],
            default => [null, null],
        };
    }

    /**
     * Gel au premier mouvement de stock (appelé avant l'enregistrement du
     * mouvement) : le prix de la fiche devient le coût du stock initial.
     * Sans effet pour un article qui avait déjà des mouvements (à régulariser),
     * déjà figé, ou sans stock initial.
     */
    public static function figerAuPremierMouvement(int $articleId): void
    {
        if (MouvementStock::where('article_id', $articleId)->exists()) {
            return;
        }

        self::sousAutorisation(self::autorisationCout($articleId, self::AUTORISATION_GEL), fn () => Article::whereKey($articleId)
            ->whereNull('cout_stock_initial_fige_le')
            ->where('stock_initial', '>', 0)
            ->update([
                'cout_stock_initial' => DB::raw('prix_unitaire'),
                'cout_stock_initial_fige_le' => now(),
            ]));
    }

    /**
     * Paramétrage tardif : un stock initial déclaré (il était nul) alors que
     * l'article a déjà des mouvements est figé au prix déclaré en même temps.
     */
    public static function figerAuParametrage(Article $article, int $ancienStockInitial): void
    {
        if ($article->cout_stock_initial_fige_le !== null
            || $ancienStockInitial > 0
            || (int) ($article->stock_initial ?? 0) <= 0
            || ! MouvementStock::where('article_id', $article->id)->exists()) {
            return;
        }

        self::sousAutorisation(self::autorisationCout((int) $article->id, self::AUTORISATION_GEL), fn () => Article::whereKey($article->id)
            ->whereNull('cout_stock_initial_fige_le')
            ->update([
                'cout_stock_initial' => $article->prix_unitaire,
                'cout_stock_initial_fige_le' => now(),
            ]));
    }

    /**
     * Correction exceptionnelle (régularisation comprise) : permission
     * dédiée, motif obligatoire, journalisée. Le coût peut rester non
     * renseigné (null) s'il est réellement inconnu.
     */
    public static function corriger(Article $article, ?float $cout, string $motif, User $par, string $origine = 'ecran'): CorrectionCoutStockInitial
    {
        if (! $par->can(self::PERMISSION)) {
            throw new AuthorizationException('Correction du coût du stock initial non autorisée.');
        }
        $motif = trim($motif);
        if (mb_strlen($motif) < self::MOTIF_MINIMUM) {
            throw ValidationException::withMessages(['motif' => 'Le motif est obligatoire ('.self::MOTIF_MINIMUM.' caractères au moins).']);
        }
        if ($cout !== null && $cout < 0) {
            throw ValidationException::withMessages(['cout_stock_initial' => 'Le coût ne peut pas être négatif.']);
        }

        return DB::transaction(function () use ($article, $cout, $motif, $par, $origine) {
            $a = Article::whereKey($article->id)->lockForUpdate()->firstOrFail();
            $correction = CorrectionCoutStockInitial::create([
                'article_id' => $a->id,
                'article' => $a->libelle,
                'ancien_cout' => $a->cout_stock_initial,
                'ancien_fige_le' => $a->cout_stock_initial_fige_le,
                'nouveau_cout' => $cout,
                'motif' => $motif,
                'origine' => $origine,
                'effectue_par' => $par->id,
                'auteur' => trim(($par->prenom ?? '').' '.($par->name ?? '')) ?: (string) $par->email,
            ]);

            // Autorisation de nature « correction », pour cet article et les
            // colonnes de coût, refermée après l'écriture même en cas d'erreur.
            self::sousAutorisation(self::autorisationCout((int) $a->id, self::AUTORISATION_CORRECTION), fn () => $a->forceFill([
                'cout_stock_initial' => $cout,
                'cout_stock_initial_fige_le' => $a->cout_stock_initial_fige_le ?? now(),
            ])->save());
            $article->setRawAttributes($a->getAttributes(), true);

            return $correction;
        });
    }

    /** H2d : autorisation à usage unique d'UNE écriture du coût du stock initial de cet article, de nature gel ou correction. */
    private static function autorisationCout(int $articleId, string $nature): AutorisationEcriture
    {
        return new AutorisationEcriture(DB::connection()->getName(), GardeEcrituresStock::TABLE_ARTICLES,
            AutorisationEcriture::MISE_A_JOUR, $articleId, GardeEcrituresStock::COLONNES_COUT, $nature);
    }

    /** Libellé lisible du statut (fiche article, commande de diagnostic). */
    public static function libelle(string $statut): string
    {
        return match ($statut) {
            self::FIGE => 'Figé',
            self::PROVISOIRE => 'Provisoire (prix actuel de la fiche, figé au premier mouvement)',
            self::A_REGULARISER => 'À régulariser (coût historique non déterminable)',
            default => 'Sans objet (aucun stock initial)',
        };
    }
}

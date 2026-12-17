<?php

namespace App\Stock;

use App\Models\Article;
use App\Models\RegularisationStockInitial as Journal;
use App\Models\User;
use App\Stock\Registre\RefusStockInitial;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Décision d'audit : un stock initial négatif ne peut plus être saisi. Les
 * stocks initiaux négatifs existants ne sont ni supprimés ni modifiés
 * automatiquement ; ils sont listés pour régularisation, et leur correction
 * est explicite (nouvelle quantité positive ou nulle), justifiée (motif) et
 * tracée (journal), réservée à la permission de correction exceptionnelle
 * du stock initial (`corriger-cout-stock-initial`, SuperAdmin).
 *
 * La régularisation ne modifie ni le stock disponible, ni les mouvements, ni
 * le coût du stock initial : un coût éventuellement requis se régularise
 * séparément (App\Stock\CoutStockInitial), jamais par une valeur inventée.
 */
final class RegularisationStockInitial
{
    /**
     * Levée de la garde Article::saving pendant une régularisation. Depuis
     * H2c-6, l'écriture passe par RegistreStock (requête conditionnelle, hors
     * événements du modèle) : le drapeau n'est plus positionné ; il reste lu
     * par Article::saving (gardes de modèle : H2d).
     */
    private static bool $enCours = false;

    public static function enCours(): bool
    {
        return self::$enCours;
    }

    /** Articles dont le stock initial est négatif (à régulariser). */
    public static function articlesNegatifs(): Builder
    {
        return Article::where('stock_initial', '<', 0)->orderBy('id');
    }

    public static function regulariser(Article $article, int $nouveauStockInitial, string $motif, User $par, string $origine = 'ecran'): Journal
    {
        if (! $par->can(CoutStockInitial::PERMISSION)) {
            throw new AuthorizationException('Régularisation du stock initial non autorisée.');
        }
        $motif = trim($motif);
        if (mb_strlen($motif) < CoutStockInitial::MOTIF_MINIMUM) {
            throw ValidationException::withMessages(['motif' => 'Le motif est obligatoire ('.CoutStockInitial::MOTIF_MINIMUM.' caractères au moins).']);
        }
        if ($nouveauStockInitial < 0) {
            throw ValidationException::withMessages(['stock_initial' => 'Le stock initial ne peut pas être négatif.']);
        }

        // H2c-6 : verrou et écriture du stock initial par RegistreStock (le
        // stock disponible n'est pas modifié, P-D5), journal dans la même
        // transaction ; 3 tentatives en cas d'interblocage, nouvelle instance
        // du registre à chaque tentative.
        return DB::transaction(function () use ($article, $nouveauStockInitial, $motif, $par, $origine) {
            $registre = new RegistreStock();
            $a = $registre->verrouiller([(int) $article->id])->get((int) $article->id)
                ?? throw (new ModelNotFoundException())->setModel(Article::class, [$article->id]);
            try {
                $ancien = $registre->regulariserStockInitialNegatif($a->id, $nouveauStockInitial);
            } catch (RefusStockInitial $e) {
                if ($e->raison !== RefusStockInitial::PAS_NEGATIF) {
                    throw $e;
                }
                throw ValidationException::withMessages(['stock_initial' => 'Le stock initial de cet article n’est pas négatif : aucune régularisation à faire.']);
            }
            $journal = Journal::create([
                'article_id' => $a->id,
                'article' => $a->libelle,
                'ancien_stock_initial' => $ancien,
                'nouveau_stock_initial' => $nouveauStockInitial,
                'motif' => $motif,
                'origine' => $origine,
                'effectue_par' => $par->id,
                'auteur' => trim(($par->prenom ?? '').' '.($par->name ?? '')) ?: (string) $par->email,
            ]);

            $article->setRawAttributes($a->fresh()->getAttributes(), true);

            return $journal;
        }, 3);
    }
}

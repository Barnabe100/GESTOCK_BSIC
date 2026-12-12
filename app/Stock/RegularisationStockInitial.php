<?php

namespace App\Stock;

use App\Models\Article;
use App\Models\RegularisationStockInitial as Journal;
use App\Models\User;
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

        return DB::transaction(function () use ($article, $nouveauStockInitial, $motif, $par, $origine) {
            $a = Article::whereKey($article->id)->lockForUpdate()->firstOrFail();
            if ((int) $a->stock_initial >= 0) {
                throw ValidationException::withMessages(['stock_initial' => 'Le stock initial de cet article n’est pas négatif : aucune régularisation à faire.']);
            }
            $journal = Journal::create([
                'article_id' => $a->id,
                'article' => $a->libelle,
                'ancien_stock_initial' => (int) $a->stock_initial,
                'nouveau_stock_initial' => $nouveauStockInitial,
                'motif' => $motif,
                'origine' => $origine,
                'effectue_par' => $par->id,
                'auteur' => trim(($par->prenom ?? '').' '.($par->name ?? '')) ?: (string) $par->email,
            ]);

            self::$enCours = true;
            try {
                $a->forceFill(['stock_initial' => $nouveauStockInitial])->save();
            } finally {
                self::$enCours = false;
            }
            $article->setRawAttributes($a->getAttributes(), true);

            return $journal;
        });
    }
}

<?php

namespace App\TableauxDeBord\Espaces;

use App\Models\Article;
use App\Models\Categorie;
use App\Models\Commande;
use App\Models\Demande;
use App\Models\User;
use App\TableauxDeBord\Indicateurs;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Tableau de bord du Consultant (D1 à D9, D-P1, Q3). Lecture seule.
 *
 * - Stocks et mouvements : toute l'organisation (capacités de consultation
 *   existantes).
 * - Demandes et articles les plus demandés : son agence ou son département
 *   (N01, User::filtrerMemeEntite).
 * - D-P1 : entrées, sorties, commandes réceptionnées et demandes clôturées
 *   suivent la période des filtres ; les articles critiques reflètent l'état
 *   actuel du stock, indépendamment de la période.
 * - Ni montant, ni nombre d'utilisateurs, ni compteur « à paramétrer ».
 */
final class Consultant implements Espace
{
    public function donnees(User $u, Request $requete): array
    {
        [$filtres, $erreur] = $this->filtres($requete);
        [$debut, $fin, $categorie, $article] = [$filtres['debut'], $filtres['fin'], $filtres['categorie'], $filtres['article']];

        $mouvements = fn () => Indicateurs::mouvements($debut, $fin, $categorie, $article);
        $demandesEntite = fn () => Demande::where('archiver', 0)->whereHas('user', fn ($q) => User::filtrerMemeEntite($q, $u));
        $critiques = Indicateurs::articlesCritiques();

        return [
            'filtres' => $filtres,
            'erreur_filtres' => $erreur,
            'categories' => Categorie::where('archiver', 0)->orderBy('libelle')->get(['id', 'libelle'])->map(fn ($c) => ['id' => $c->id, 'libelle' => $c->libelle])->all(),
            'articles' => Article::where('archiver', 0)->orderBy('libelle')->get(['id', 'libelle'])->map(fn ($a) => ['id' => $a->id, 'libelle' => $a->libelle])->all(),
            'indicateurs' => [
                'entrees' => (int) $mouvements()->where('mouvement_stocks.type', 'ENTREE')->sum('mouvement_stocks.quantite'),
                'sorties' => (int) $mouvements()->whereIn('mouvement_stocks.type', ['SORTIE', 'REBUT'])->sum('mouvement_stocks.quantite'),
                'critiques' => (clone $critiques)->count(),
                'ruptures' => (clone $critiques)->where('stock_disponible', '<=', 0)->count(),
                'commandes_receptionnees' => Commande::where('archiver', 0)->where('livraison', 1)
                    ->whereBetween('date_livraison', [$debut->copy()->startOfDay(), $fin->copy()->endOfDay()])->count(),
                'cloturees_entite' => $demandesEntite()->where('statut', Indicateurs::CLOTUREE)
                    ->whereBetween('date_reception', [$debut->copy()->startOfDay(), $fin->copy()->endOfDay()])->count(),
            ],
            'entite' => Indicateurs::libelleEntite($u),
            'totaux' => [
                'top_articles' => DB::table('article_demande')
                    ->join('articles', 'articles.id', '=', 'article_demande.article_id')
                    ->join('demandes', 'demandes.id', '=', 'article_demande.demande_id')
                    ->whereIn('article_demande.demande_id', $demandesEntite()->select('id'))
                    ->where('article_demande.archiver', 0)
                    ->whereBetween('demandes.date', [$debut->toDateString(), $fin->toDateString()])
                    ->when($categorie, fn ($q) => $q->where('articles.categorie_id', $categorie))
                    ->when($article, fn ($q) => $q->where('articles.id', $article))
                    ->distinct()->count('articles.id'),
                'derniers_mouvements' => $mouvements()->count(),
            ],
            'graphique' => Indicateurs::mouvementsParMois(now()->startOfMonth()->subMonths(11), 12, $categorie, $article),
            'top_articles' => DB::table('article_demande')
                ->join('articles', 'articles.id', '=', 'article_demande.article_id')
                ->join('demandes', 'demandes.id', '=', 'article_demande.demande_id')
                ->whereIn('article_demande.demande_id', $demandesEntite()->select('id'))
                ->where('article_demande.archiver', 0)
                ->whereBetween('demandes.date', [$debut->toDateString(), $fin->toDateString()])
                ->when($categorie, fn ($q) => $q->where('articles.categorie_id', $categorie))
                ->when($article, fn ($q) => $q->where('articles.id', $article))
                ->select('articles.libelle', DB::raw('SUM(article_demande.quantite) as quantite'), DB::raw('COUNT(DISTINCT article_demande.demande_id) as demandes'))
                ->groupBy('articles.id', 'articles.libelle')
                ->orderByDesc('quantite')->orderBy('articles.libelle')->take(Indicateurs::APERCU)->get()
                ->map(fn ($l) => ['libelle' => $l->libelle, 'quantite' => (int) $l->quantite, 'demandes' => (int) $l->demandes])->all(),
            'derniers_mouvements' => $mouvements()
                ->select('mouvement_stocks.date_mouvement', 'mouvement_stocks.type', 'articles.libelle', 'mouvement_stocks.quantite', 'mouvement_stocks.motif', 'mouvement_stocks.reference_source', 'mouvement_stocks.source_type')
                ->orderByDesc('mouvement_stocks.date_mouvement')->orderByDesc('mouvement_stocks.id')->take(Indicateurs::APERCU)->get()
                ->map(fn ($m) => ['date' => Carbon::parse($m->date_mouvement), 'type' => $m->type, 'article' => $m->libelle, 'quantite' => (int) $m->quantite,
                    'origine' => $this->origine($m)])->all(),
        ];
    }

    /** Origine lisible (D6) : référence métier enregistrée, sinon motif. */
    private function origine(object $m): string
    {
        return match ($m->source_type) {
            \App\Stock\OrigineMouvement::DEMANDE => 'Livraison '.$m->reference_source,
            \App\Stock\OrigineMouvement::COMMANDE => 'Réception '.$m->reference_source,
            \App\Stock\OrigineMouvement::MISE_AU_REBUT => 'Mise au rebut',
            default => (string) ($m->motif ?: '—'),
        };
    }

    /**
     * D5 : date de début, date de fin, catégorie, article ; période initiale :
     * 12 mois glissants. Une saisie invalide est ignorée (période initiale).
     *
     * @return array{0: array, 1: ?string}
     */
    private function filtres(Request $r): array
    {
        $finDefaut = now()->startOfDay();
        $debutDefaut = $finDefaut->copy()->subMonthsNoOverflow(12)->addDay();
        $erreur = null;

        $debut = $this->date($r->query('date_debut')) ?? $debutDefaut;
        $fin = $this->date($r->query('date_fin')) ?? $finDefaut;

        if ($debut->gt($fin)) {
            [$debut, $fin] = [$debutDefaut, $finDefaut];
            $erreur = 'La date de début doit précéder la date de fin : la période initiale (12 mois glissants) est appliquée.';
        }

        $categorie = filter_var($r->query('categorie'), FILTER_VALIDATE_INT) ?: null;
        $article = filter_var($r->query('article'), FILTER_VALIDATE_INT) ?: null;

        return [[
            'debut' => $debut,
            'fin' => $fin,
            'categorie' => $categorie && Categorie::whereKey($categorie)->exists() ? $categorie : null,
            'article' => $article && Article::whereKey($article)->where('archiver', 0)->exists() ? $article : null,
            'initiale' => $debut->equalTo($debutDefaut) && $fin->equalTo($finDefaut),
        ], $erreur];
    }

    private function date(mixed $valeur): ?Carbon
    {
        if (! is_string($valeur) || ! preg_match('/^\d{4}-\d{2}-\d{2}$/', $valeur)) {
            return null;
        }

        try {
            $d = Carbon::createFromFormat('!Y-m-d', $valeur);
        } catch (\Throwable) {
            return null;
        }

        return $d && $d->format('Y-m-d') === $valeur ? $d->startOfDay() : null;
    }

    public function compteur(User $u): ?int
    {
        return null;
    }
}

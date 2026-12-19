<?php

namespace App\TableauxDeBord\Espaces;

use App\Autorisation\Capacites;
use App\Models\Article;
use App\Models\Commande;
use App\Models\Demande;
use App\Models\HistoriqueDemande;
use App\Models\User;
use App\TableauxDeBord\DelaisDemandes;
use App\TableauxDeBord\Indicateurs;
use App\TableauxDeBord\JoursOuvres;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Tableau de bord du Gestionnaire (C1 à C9, C-Q1, Q3, Q4).
 *
 * Droits existants : circuit des demandes (traitement, livraison), commandes,
 * stocks. Exactement six indicateurs opérationnels ; le montant figure dans
 * une zone financière distincte (C-Q1). Alerte de retard de l'étape
 * « Gestionnaire » (Q4) ; aucune alerte de délai pour les commandes.
 * Ni administration des comptes ni nombre d'utilisateurs.
 */
final class Gestionnaire implements Espace
{
    public const ETAPE = 'gestionnaire';

    public function donnees(User $u, Request $requete): array
    {
        $aAttribuer = DelaisDemandes::evaluer(self::ETAPE, Demande::with(['user.agence', 'user.departement'])
            ->where('archiver', 0)->where('statut', 'En attente gestionnaire')->get());

        $aLivrer = Demande::with(['user.agence', 'user.departement', 'articles.article'])
            ->where('archiver', 0)->where('statut', 'En attente livraison')->where('validation_finale', 1)->get();
        $finalesLivraison = HistoriqueDemande::whereIn('demande_id', $aLivrer->pluck('id'))->where('action', \App\Demandes\JournalDemandes::VALIDATION_FINALE)
            ->selectRaw('demande_id, MAX(created_at) as d')->groupBy('demande_id')->pluck('d', 'demande_id');

        $bloquees = $aLivrer->filter(fn (Demande $d) => $this->estBloquee($d));

        $commandesPreparation = Commande::with('articles')->where('archiver', 0)->where('statut', 'En préparation')->get();
        $pretes = $commandesPreparation->filter(fn (Commande $c) => $c->articles->isNotEmpty()
            && abs($c->articles->sum(fn ($l) => $l->quantite * $l->prix_unitaire) - (float) $c->montant) < 0.005);
        $aReceptionner = Commande::with('fournisseur')->where('archiver', 0)->where('validation', 1)->where('livraison', 0)->whereNotIn('statut', Commande::STATUTS_CLOTURES)->get();

        $critiques = Indicateurs::articlesCritiques();

        // File des demandes : bloquées, puis en retard (ancienneté), puis normales.
        $file = collect();
        foreach ($aLivrer as $d) {
            $depart = isset($finalesLivraison[$d->id]) ? Carbon::parse($finalesLivraison[$d->id]) : ($d->date_validation_finale ? Carbon::parse($d->date_validation_finale) : null);
            $bloquee = $bloquees->contains('id', $d->id);
            $file->push($this->ligne($d, $bloquee ? 0 : 2, $bloquee ? 'Bloquée' : 'Normale', $bloquee ? 'À livrer : stock insuffisant ('.$this->articlesManquants($d).')' : 'À livrer', $depart, $depart ? JoursOuvres::ecoules($depart) : null, 'livraison'));
        }
        foreach ($aAttribuer as $l) {
            $file->push($this->ligne($l['demande'], $l['en_retard'] ? 1 : 2, $l['en_retard'] ? 'En retard' : 'Normale', 'Quantités à attribuer', $l['depart'], $l['jours'], 'attribution'));
        }
        $file = $file->sortBy([['rang', 'asc'], [fn ($a, $b) => ($a['depart']?->timestamp ?? PHP_INT_MAX) <=> ($b['depart']?->timestamp ?? PHP_INT_MAX)]])->values();

        return [
            'seuil' => DelaisDemandes::seuil(self::ETAPE),
            'retards' => $aAttribuer->where('en_retard', true)->count(),
            // Six indicateurs opérationnels exactement (C2).
            'indicateurs' => [
                'a_attribuer' => $aAttribuer->count(),
                'a_livrer' => $aLivrer->count(),
                'bloquees' => $bloquees->count(),
                'receptions' => Demande::where('archiver', 0)->where('statut', 'En attente réception demandeur')->count(),
                'commandes_preparation' => $commandesPreparation->count(),
                'commandes_pretes' => $pretes->count(),
                'commandes_a_receptionner' => $aReceptionner->count(),
                'critiques' => (clone $critiques)->count(),
                'ruptures' => (clone $critiques)->where('stock_disponible', '<=', 0)->count(),
            ],
            // C-Q1 et Q5 : zone financière distincte (profil autorisé).
            'finances' => Capacites::autorise($u, 'voir-montant-commandes') ? Indicateurs::montantCommandesValidees(now()->year) : null,
            'file_demandes' => $file->take(Indicateurs::APERCU)->all(),
            'file_commandes' => $commandesPreparation->map(fn (Commande $c) => [
                'ulid' => $c->ulid, 'numero' => $c->numero_bon_commande, 'origine' => $c->fournisseur->nom ?? '—',
                'etape' => $pretes->contains('id', $c->id) ? 'En préparation, prête à soumettre' : 'En préparation',
                'depuis' => Carbon::parse($c->created_at), 'action' => 'Ouvrir',
            ])->concat($aReceptionner->map(fn (Commande $c) => [
                'ulid' => $c->ulid, 'numero' => $c->numero_bon_commande, 'origine' => $c->fournisseur->nom ?? '—',
                'etape' => 'Validée, à réceptionner', 'depuis' => Carbon::parse($c->validee_le ?? $c->updated_at), 'action' => 'Réceptionner',
            ]))->sortBy(fn ($c) => $c['depuis']->timestamp)->values()->take(Indicateurs::APERCU)->all(),
            'graphique' => Indicateurs::mouvementsParMois(now()->startOfMonth()->subMonths(5), 6),
            'alertes_stock' => (clone $critiques)->orderBy('stock_disponible')->orderBy('libelle')->take(Indicateurs::APERCU)->get()
                ->map(fn (Article $a) => ['libelle' => $a->libelle, 'disponible' => (int) $a->stock_disponible, 'seuil' => (int) $a->stock_securite,
                    'rupture' => (int) $a->stock_disponible <= 0, 'accorde_non_livre' => $this->accordeNonLivre($a->id)])->all(),
            'a_parametrer' => Indicateurs::articlesAParametrer(),
            'totaux' => [
                'file_demandes' => $file->count(),
                'file_commandes' => $commandesPreparation->count() + $aReceptionner->count(),
                'alertes_stock' => (clone $critiques)->count(),
                'activite' => HistoriqueDemande::count(),
            ],
            'activite' => HistoriqueDemande::with('demande')->orderByDesc('id')->take(Indicateurs::APERCU)->get()
                ->map(fn (HistoriqueDemande $h) => ['date' => Carbon::parse($h->created_at), 'ulid' => $h->demande?->ulid, 'numero' => $h->demande?->numero,
                    'libelle' => $h->libelleAction().($h->motif && $h->action === \App\Demandes\JournalDemandes::MODIFICATION_QUANTITES ? ' : « '.$h->motif.' »' : ''),
                    'auteur' => $h->auteur])->all(),
        ];
    }

    private function ligne(Demande $d, int $rang, string $priorite, string $etape, ?Carbon $depart, ?int $jours, string $type): array
    {
        return ['rang' => $rang, 'priorite' => $priorite, 'ulid' => $d->ulid, 'numero' => $d->numero, 'origine' => Indicateurs::libelleEntite($d->user),
            'etape' => $etape, 'depart' => $depart, 'jours' => $jours, 'type' => $type];
    }

    /** C3 : bloquée si une quantité accordée dépasse le stock disponible actuel. */
    private function estBloquee(Demande $d): bool
    {
        return $d->articles->where('archiver', 0)
            ->contains(fn ($l) => $l->article && (int) $l->quantite_accordee > (int) $l->article->stock_disponible);
    }

    private function articlesManquants(Demande $d): string
    {
        return $d->articles->where('archiver', 0)
            ->filter(fn ($l) => $l->article && (int) $l->quantite_accordee > (int) $l->article->stock_disponible)
            ->map(fn ($l) => $l->article->libelle)->implode(', ');
    }

    /** C6 : quantités accordées de demandes validées par le gestionnaire, non encore livrées. */
    private function accordeNonLivre(int $articleId): int
    {
        return (int) DB::table('article_demande')
            ->join('demandes', 'demandes.id', '=', 'article_demande.demande_id')
            ->where('article_demande.article_id', $articleId)
            ->where('article_demande.archiver', 0)
            ->where('demandes.archiver', 0)
            ->where('demandes.validation_gestionnaire', 1)
            ->where('demandes.livraison', 0)
            ->sum('article_demande.quantite_accordee');
    }

    /** Compteur : demandes en retard à son étape. */
    public function compteur(User $u): ?int
    {
        $retards = DelaisDemandes::evaluer(self::ETAPE, Demande::where('archiver', 0)->where('statut', 'En attente gestionnaire')->get())
            ->where('en_retard', true)->count();

        return $retards ?: null;
    }
}

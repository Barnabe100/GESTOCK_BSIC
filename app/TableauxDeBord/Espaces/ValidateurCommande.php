<?php

namespace App\TableauxDeBord\Espaces;

use App\Autorisation\Capacites;
use App\Models\Commande;
use App\Models\User;
use App\TableauxDeBord\Indicateurs;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;

/**
 * Tableau de bord du ValidateurCommande (H1 à H7, Q5).
 *
 * - « À valider » : validation = 0, statut « Prête pour validation », non
 *   archivées (jamais le seul statut : il reste « Prête pour validation »
 *   après la validation).
 * - Décision uniquement après consultation du détail ; aucun rejet de
 *   commande ; aucune réception (Gestionnaire seul) ; la personne qui a
 *   soumis ne valide pas (contrôle existant de CommandeController::valider).
 * - Aucun seuil de retard pour les commandes.
 * - Ni stock, ni nombre d'utilisateurs, ni demandes d'autrui.
 */
final class ValidateurCommande implements Espace
{
    private function aValider(): Builder
    {
        return Commande::where('archiver', 0)->where('validation', 0)->where('statut', 'Prête pour validation');
    }

    public function donnees(User $u, Request $requete): array
    {
        $soumetteurs = fn ($ids) => User::whereIn('id', array_filter($ids))->get()->keyBy('id');

        $aValider = $this->aValider()->with('fournisseur')->orderBy('soumise_le')->orderBy('id')->get();
        $historique = Commande::with('fournisseur')->where('archiver', 0)->where('validation', 1)
            ->orderByDesc('validee_le')->orderByDesc('id')->take(Indicateurs::APERCU)->get();
        $noms = $soumetteurs(array_merge($aValider->pluck('soumise_par')->all(), $historique->pluck('soumise_par')->all(), $historique->pluck('validee_par')->all()));
        $nom = fn ($id) => $id && isset($noms[$id]) ? Indicateurs::nomCourt($noms[$id]) : '—';
        // Q5 : montants seulement pour un profil autorisé (ni calculés ni transmis sinon).
        $voirMontant = Capacites::autorise($u, 'voir-montant-commandes');

        return [
            'indicateurs' => [
                'a_valider' => $aValider->count(),
                'validees_mois' => Commande::where('archiver', 0)->where('validation', 1)->where('validee_le', '>=', now()->startOfMonth())->count(),
                'mois' => Indicateurs::moisEnCours(),
                'en_attente_reception' => Commande::where('archiver', 0)->where('validation', 1)->where('livraison', 0)->whereNotIn('statut', Commande::STATUTS_CLOTURES)->count(),
            ],
            'finances' => $voirMontant ? Indicateurs::montantCommandesValidees(now()->year) : null,
            'a_valider' => $aValider->take(Indicateurs::APERCU)->map(fn (Commande $c) => [
                'ulid' => $c->ulid, 'numero' => $c->numero_bon_commande, 'fournisseur' => $c->fournisseur->nom ?? '—',
                'montant' => $voirMontant ? (float) $c->montant : null, 'soumise_par' => $nom($c->soumise_par),
                'soumise_le' => $c->soumise_le ? Carbon::parse($c->soumise_le) : null,
                // Règle 3.6 (information) : il ne peut pas valider ce qu'il a soumis.
                'soumise_par_moi' => (int) $c->soumise_par === (int) $u->id,
            ])->all(),
            'historique' => $historique->map(fn (Commande $c) => [
                'ulid' => $c->ulid, 'numero' => $c->numero_bon_commande, 'montant' => $voirMontant ? (float) $c->montant : null,
                'soumise_par' => $nom($c->soumise_par), 'soumise_le' => $c->soumise_le ? Carbon::parse($c->soumise_le) : null,
                'validee_par' => $nom($c->validee_par), 'validee_le' => $c->validee_le ? Carbon::parse($c->validee_le) : null,
                'recue' => (bool) $c->livraison, 'recue_le' => $c->date_livraison ? Carbon::parse($c->date_livraison) : null,
            ])->all(),
            'totaux' => [
                'a_valider' => $aValider->count(),
                'historique' => Commande::where('archiver', 0)->where('validation', 1)->count(),
            ],
        ];
    }

    /** Compteur : commandes à valider. */
    public function compteur(User $u): ?int
    {
        return $this->aValider()->count() ?: null;
    }
}

<?php

namespace App\TableauxDeBord\Espaces;

use App\Autorisation\Capacites;
use App\Models\Commande;
use App\Models\Demande;
use App\Models\User;
use App\Support\ProtectionsBase;
use App\TableauxDeBord\Administration;
use App\TableauxDeBord\Indicateurs;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Tableau de bord du SuperAdmin (F1 à F9, F-P1, Q2, Q3, Q5, P-ADM).
 *
 * Supervision seulement : aucune action opérationnelle (valider, livrer,
 * réceptionner) depuis le tableau de bord. Protections en base : état réel
 * (information_schema, même source que gestok:verifier-protections-base),
 * réservé au SuperAdmin.
 */
final class SuperAdmin implements Espace
{
    public function donnees(User $u, Request $requete): array
    {
        $demandes = Demande::query();
        $annee = now()->year;
        $debut = now()->startOfMonth()->subMonths(11);

        return [
            'protections' => $this->protections(),
            'comptes' => Administration::comptes(),
            'remplacements' => Administration::remplacementsApercu(),
            'indicateurs' => [
                'en_cours' => Demande::where('archiver', 0)->where('statut', '!=', Indicateurs::CLOTUREE)->count(),
                // F-P1 : année civile en cours.
                'cloturees' => Indicateurs::clotureesAnnee($demandes, $annee),
                'annee' => $annee,
                'commandes_livrees' => Commande::where('archiver', 0)->where('livraison', 1)->count(),
                'commandes_a_receptionner' => Commande::where('archiver', 0)->where('validation', 1)->where('livraison', 0)->whereNotIn('statut', Commande::STATUTS_CLOTURES)->count(),
                'a_parametrer' => Indicateurs::articlesAParametrer(),
            ],
            'finances' => Capacites::autorise($u, 'voir-montant-commandes') ? Indicateurs::montantCommandesValidees($annee) : null,
            'circuit' => Indicateurs::circuit(Demande::query()),
            'etape_choisie' => Indicateurs::listeEtape(Demande::query(), $requete->query('etape')),
            // F-P1 : tendances sur douze mois glissants.
            'tendances' => $this->tendances($debut),
            'structure' => Administration::structure(),
            'actions' => Administration::dernieresActions(),
            'totaux' => ['actions' => Administration::nombreActions()],
        ];
    }

    /** @return array{etat: ?array<string, bool>, toutes_presentes: ?bool} */
    private function protections(): array
    {
        try {
            $etat = ProtectionsBase::etat();
        } catch (\Throwable) {
            return ['etat' => null, 'toutes_presentes' => null];
        }

        return ['etat' => $etat, 'toutes_presentes' => ! in_array(false, $etat, true)];
    }

    private function tendances(\Illuminate\Support\Carbon $debut): array
    {
        $fin = $debut->copy()->addMonths(12);

        $demandes = Demande::where('archiver', 0)->where('date', '>=', $debut->toDateString())->where('date', '<', $fin->toDateString())
            ->selectRaw("DATE_FORMAT(date, '%Y-%m') as mois, COUNT(*) as total")->groupBy('mois')->pluck('total', 'mois');
        $commandes = Commande::where('archiver', 0)->where('validation', 1)->where('validee_le', '>=', $debut)->where('validee_le', '<', $fin)
            ->select(DB::raw("DATE_FORMAT(validee_le, '%Y-%m') as mois"), DB::raw('COUNT(*) as total'))->groupBy('mois')->pluck('total', 'mois');

        $resultat = ['mois' => [], 'demandes' => [], 'commandes' => []];
        for ($i = 0; $i < 12; $i++) {
            $cle = $debut->copy()->addMonths($i)->format('Y-m');
            $resultat['mois'][] = $cle;
            $resultat['demandes'][] = (int) ($demandes[$cle] ?? 0);
            $resultat['commandes'][] = (int) ($commandes[$cle] ?? 0);
        }

        return $resultat;
    }

    /** Compteur : remplacements expirant bientôt ou protections absentes. */
    public function compteur(User $u): ?int
    {
        return count(Administration::remplacements()['expirant']) ?: null;
    }
}

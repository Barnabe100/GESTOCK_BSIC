<?php

namespace App\TableauxDeBord\Espaces;

use App\Demandes\JournalDemandes;
use App\Models\Demande;
use App\Models\HistoriqueDemande;
use App\Models\User;
use App\TableauxDeBord\DelaisDemandes;
use App\TableauxDeBord\Indicateurs;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;

/**
 * Tableau de bord du ValidateurDemande (G1 à G6, Q4).
 *
 * Décision uniquement sur la fiche. Toutes les demandes sont consultables
 * (consulter-toutes-demandes, droit existant) ; ses propres demandes ne sont
 * jamais décidables par lui. Aucun montant, aucun stock, aucun nombre
 * d'utilisateurs.
 */
final class ValidateurDemande implements Espace
{
    public const ETAPE = 'validation_finale';

    private function aExaminer(User $u): Builder
    {
        return Demande::where('archiver', 0)->where('statut', 'En attente validation finale')->where('user_id', '!=', $u->id);
    }

    public function donnees(User $u, Request $requete): array
    {
        $file = DelaisDemandes::evaluer(self::ETAPE, $this->aExaminer($u)->with(['user.agence', 'user.departement', 'articles'])->get());
        $modifiees = $this->quantitesModifiees($file->pluck('demande.id')->all());

        return [
            'seuil' => DelaisDemandes::seuil(self::ETAPE),
            'retards' => $file->where('en_retard', true)->count(),
            'indicateurs' => [
                'en_attente' => $file->count(),
                'rejets' => Demande::where('archiver', 0)->rejeteeActuellementPar(JournalDemandes::REJET_FINAL)->count(),
                'validees_mois' => Indicateurs::valideesCeMois(JournalDemandes::VALIDATION_FINALE),
                'mois' => Indicateurs::moisEnCours(),
                'delai_moyen' => Indicateurs::delaiMoyen($u, self::ETAPE, [JournalDemandes::VALIDATION_FINALE, JournalDemandes::REJET_FINAL]),
            ],
            'file' => $file->take(Indicateurs::APERCU)->map(function ($l) use ($modifiees) {
                $lignes = $l['demande']->articles->where('archiver', 0);

                return [
                    'ulid' => $l['demande']->ulid,
                    'numero' => $l['demande']->numero,
                    'demandeur' => Indicateurs::nomCourt($l['demande']->user),
                    'entite' => Indicateurs::libelleEntite($l['demande']->user),
                    'objet' => $l['demande']->objet,
                    'lignes' => $lignes->count(),
                    'lignes_accordees' => $lignes->filter(fn ($a) => (int) $a->quantite_accordee > 0)->count(),
                    'quantites_modifiees' => in_array($l['demande']->id, $modifiees, true),
                    'depart' => $l['depart'],
                    'jours' => $l['jours'],
                    'en_retard' => $l['en_retard'],
                ];
            })->all(),
            'circuit' => Indicateurs::circuit(Demande::query()),
            'etape_choisie' => Indicateurs::listeEtape(Demande::query(), $requete->query('etape')),
            'decisions' => Indicateurs::dernieresDecisions($u, [JournalDemandes::VALIDATION_FINALE, JournalDemandes::REJET_FINAL]),
            'totaux' => [
                'file' => $file->count(),
                'decisions' => Indicateurs::nombreDecisions($u, [JournalDemandes::VALIDATION_FINALE, JournalDemandes::REJET_FINAL]),
            ],
        ];
    }

    /**
     * G4 : demandes dont les quantités accordées ont été modifiées (avec
     * motif) depuis la dernière validation du gestionnaire, c'est-à-dire
     * dans le passage actuel à l'étape.
     *
     * @return list<int>
     */
    private function quantitesModifiees(array $ids): array
    {
        if ($ids === []) {
            return [];
        }

        return HistoriqueDemande::from('historique_demandes as m')
            ->whereIn('m.demande_id', $ids)
            ->where('m.action', JournalDemandes::MODIFICATION_QUANTITES)
            ->whereRaw('m.id > COALESCE((SELECT MAX(v.id) FROM historique_demandes v WHERE v.demande_id = m.demande_id AND v.action = ?), 0)', [JournalDemandes::VALIDATION_GESTIONNAIRE])
            ->distinct()->pluck('m.demande_id')->map(fn ($id) => (int) $id)->all();
    }

    /** Compteur : demandes en retard à son étape. */
    public function compteur(User $u): ?int
    {
        $retards = DelaisDemandes::evaluer(self::ETAPE, $this->aExaminer($u)->get())->where('en_retard', true)->count();

        return $retards ?: null;
    }
}

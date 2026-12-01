<?php

namespace App\TableauxDeBord\Espaces;

use App\Demandes\JournalDemandes;
use App\Models\Demande;
use App\Models\InterimValidation;
use App\Models\User;
use App\TableauxDeBord\DelaisDemandes;
use App\TableauxDeBord\Indicateurs;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;

/**
 * Tableau de bord du Supérieur (B1 à B8, Q4).
 *
 * Périmètre strict, identique à sa liste « Demandes à valider » : son entité
 * de validation et les entités dont il assure un remplacement officiel EN
 * VIGUEUR (User::filtrerEntitesDeValidation). Ses propres demandes ne sont
 * jamais « à valider » par lui. Aucune décision depuis le tableau de bord.
 * Ni montant, ni stock, ni nombre d'utilisateurs.
 */
final class Superieur implements Espace
{
    public const ETAPE = 'superieur';

    private function perimetre(User $u): Builder
    {
        return Demande::query()->whereHas('user', fn ($q) => User::filtrerEntitesDeValidation($q, $u));
    }

    /** Demandes décidables : en attente supérieur, non archivées, hors ses propres demandes. */
    private function aValider(User $u): Builder
    {
        return $this->perimetre($u)->where('archiver', 0)->where('statut', 'En attente supérieur')->where('user_id', '!=', $u->id);
    }

    public function donnees(User $u, Request $requete): array
    {
        $file = DelaisDemandes::evaluer(self::ETAPE, $this->aValider($u)->with(['user.agence', 'user.departement'])->get());
        $retards = $file->where('en_retard', true)->count();
        $entitePropre = $u->hasRole('Superieur') ? $u->entiteDeValidation() : null;
        $suspendu = \App\Services\GestionInterims::estSuspendu($u);

        return [
            'seuil' => DelaisDemandes::seuil(self::ETAPE),
            'perimetre' => [
                'titulaire' => $entitePropre && ! $suspendu ? InterimValidation::libelle($entitePropre) : null,
                // Titulaire remplacé : il n'exerce pas sa fonction pendant la période.
                'suspendu_jusquau' => $suspendu ? \App\Services\GestionInterims::remplacementsEffectifs(null, null, $u->id)->max('fin_le') : null,
                // Décision B : remplacements effectifs exercés (entité et titulaire remplacés).
                'remplacements' => \App\Services\GestionInterims::remplacementsEffectifs(null, $u->id)
                    ->map(fn (InterimValidation $i) => ['libelle' => $i->libelleEntite(), 'remplace' => Indicateurs::nomCourt($i->remplace), 'fin' => $i->fin_le])->values()->all(),
            ],
            'retards' => $retards,
            'indicateurs' => [
                'en_attente' => $file->count(),
                'rejets' => $this->perimetre($u)->where('archiver', 0)->rejeteeActuellementPar(JournalDemandes::REJET_SUPERIEUR)->count(),
                'validees_mois' => Indicateurs::valideesCeMois(JournalDemandes::VALIDATION_SUPERIEUR, $this->perimetre($u)),
                'mois' => Indicateurs::moisEnCours(),
                'delai_moyen' => Indicateurs::delaiMoyen($u, self::ETAPE, [JournalDemandes::VALIDATION_SUPERIEUR, JournalDemandes::REJET_SUPERIEUR]),
            ],
            'file' => $file->take(Indicateurs::APERCU)->map(fn ($l) => [
                'ulid' => $l['demande']->ulid,
                'numero' => $l['demande']->numero,
                'demandeur' => Indicateurs::nomCourt($l['demande']->user),
                'entite' => Indicateurs::libelleEntite($l['demande']->user),
                'objet' => $l['demande']->objet,
                'depart' => $l['depart'],
                'jours' => $l['jours'],
                'en_retard' => $l['en_retard'],
            ])->all(),
            'circuit' => Indicateurs::circuit($this->perimetre($u)),
            'etape_choisie' => Indicateurs::listeEtape($this->perimetre($u), $requete->query('etape')),
            'decisions' => Indicateurs::dernieresDecisions($u, [JournalDemandes::VALIDATION_SUPERIEUR, JournalDemandes::REJET_SUPERIEUR]),
            'totaux' => [
                'file' => $file->count(),
                'decisions' => Indicateurs::nombreDecisions($u, [JournalDemandes::VALIDATION_SUPERIEUR, JournalDemandes::REJET_SUPERIEUR]),
            ],
        ];
    }

    /** Compteur : demandes en retard à son étape. */
    public function compteur(User $u): ?int
    {
        $retards = DelaisDemandes::evaluer(self::ETAPE, $this->aValider($u)->get())->where('en_retard', true)->count();

        return $retards ?: null;
    }
}

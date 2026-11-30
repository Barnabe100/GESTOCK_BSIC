<?php

namespace App\TableauxDeBord;

use App\Demandes\JournalDemandes;
use App\Models\Demande;
use App\Models\HistoriqueDemande;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * Q4 (décision validée) : alertes de retard des trois étapes de validation
 * des demandes. Aucun seuil pour les commandes.
 *
 * Les jours sont comptés en jours ouvrés (JoursOuvres) : hors samedis,
 * dimanches et jours fériés du Burkina Faso configurés (JoursFeries). Les
 * événements de départ et les seuils par étape sont inchangés.
 *
 * Départ du délai (B-P1) :
 * - supérieur : dernière `soumission` ou `nouvelle_soumission` ;
 * - gestionnaire : `validation_superieur` ;
 * - validation finale : `validation_gestionnaire` ou dernière `modification_quantites`.
 *
 * Le départ est lu dans le journal des décisions (historique_demandes). Pour
 * une demande antérieure au journal (29/11/2026), la date de décision déjà
 * enregistrée sur la demande est utilisée quand elle existe (gestionnaire :
 * date_validation_superieur ; validation finale : date_validation_gestionnaire).
 * À l'étape du supérieur, aucune date de soumission n'existait : le départ est
 * alors inconnu et aucune alerte n'est émise (limite documentée).
 */
final class DelaisDemandes
{
    public const ETAPES = [
        'superieur' => [
            'statut' => 'En attente supérieur',
            'departs' => [JournalDemandes::SOUMISSION, JournalDemandes::NOUVELLE_SOUMISSION],
            'repli' => null,
        ],
        'gestionnaire' => [
            'statut' => 'En attente gestionnaire',
            'departs' => [JournalDemandes::VALIDATION_SUPERIEUR],
            'repli' => 'date_validation_superieur',
        ],
        'validation_finale' => [
            'statut' => 'En attente validation finale',
            'departs' => [JournalDemandes::VALIDATION_GESTIONNAIRE, JournalDemandes::MODIFICATION_QUANTITES],
            'repli' => 'date_validation_gestionnaire',
        ],
    ];

    /** Seuil de l'étape (fichier de configuration), 3 jours ouvrés par défaut. */
    public static function seuil(string $etape): int
    {
        self::verifierEtape($etape);

        return max(0, (int) config("tableaux_de_bord.seuils_retard_jours_ouvres.{$etape}", 3));
    }

    /**
     * Départ du délai de chaque demande à l'étape donnée.
     *
     * @param  Collection<int, Demande>  $demandes
     * @return array<int, Carbon|null> identifiant interne => départ
     */
    public static function departs(string $etape, Collection $demandes): array
    {
        self::verifierEtape($etape);
        $definition = self::ETAPES[$etape];

        $journal = $demandes->isEmpty() ? collect() : HistoriqueDemande::query()
            ->whereIn('demande_id', $demandes->pluck('id'))
            ->whereIn('action', $definition['departs'])
            ->selectRaw('demande_id, MAX(created_at) as depart')
            ->groupBy('demande_id')
            ->pluck('depart', 'demande_id');

        $departs = [];
        foreach ($demandes as $demande) {
            $depart = $journal[$demande->id] ?? ($definition['repli'] ? $demande->{$definition['repli']} : null);
            $departs[$demande->id] = $depart ? Carbon::parse($depart) : null;
        }

        return $departs;
    }

    /**
     * Situation d'une demande : jours ouvrés écoulés et retard (strictement
     * plus de jours que le seuil de l'étape).
     *
     * @return array{depart: ?Carbon, jours: ?int, en_retard: bool}
     */
    public static function situation(string $etape, ?Carbon $depart, ?Carbon $maintenant = null): array
    {
        if ($depart === null) {
            return ['depart' => null, 'jours' => null, 'en_retard' => false];
        }

        $jours = JoursOuvres::ecoules($depart, $maintenant ?? now());

        return ['depart' => $depart, 'jours' => $jours, 'en_retard' => $jours > self::seuil($etape)];
    }

    /**
     * Demandes en attente à l'étape, avec leur situation, triées par
     * ancienneté (départ le plus ancien d'abord ; départ inconnu en dernier).
     *
     * @param  Collection<int, Demande>  $demandes  demandes déjà filtrées sur le périmètre et l'étape
     * @return Collection<int, array{demande: Demande, depart: ?Carbon, jours: ?int, en_retard: bool}>
     */
    public static function evaluer(string $etape, Collection $demandes): Collection
    {
        $departs = self::departs($etape, $demandes);

        return $demandes
            ->map(fn (Demande $d) => ['demande' => $d] + self::situation($etape, $departs[$d->id] ?? null))
            ->sortBy(fn ($l) => $l['depart']?->timestamp ?? PHP_INT_MAX)
            ->values();
    }

    private static function verifierEtape(string $etape): void
    {
        if (! isset(self::ETAPES[$etape])) {
            throw new \InvalidArgumentException("Étape de délai inconnue : {$etape}.");
        }
    }
}

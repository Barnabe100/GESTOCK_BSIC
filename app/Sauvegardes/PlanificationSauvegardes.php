<?php

namespace App\Sauvegardes;

use App\Models\SauvegardePolitique;
use Illuminate\Support\Carbon;

/**
 * Calcul de la prochaine exécution d'une politique, dans le fuseau de
 * l'application (config app.timezone) :
 * - quotidienne : chaque jour à l'heure indiquée ;
 * - hebdomadaire : aux jours ISO indiqués (1 = lundi … 7 = dimanche) ;
 * - mensuelle : le jour indiqué (1 à 28, présent dans tous les mois).
 *
 * Une échéance manquée (serveur arrêté, planificateur inactif) donne lieu à
 * UNE seule exécution de rattrapage au passage suivant, jamais à une rafale.
 */
final class PlanificationSauvegardes
{
    public static function prochaine(SauvegardePolitique $p, Carbon $apres): Carbon
    {
        [$h, $m] = array_map('intval', explode(':', $p->heure)) + [0, 0];
        $fuseau = config('app.timezone');
        $base = $apres->copy()->setTimezone($fuseau);

        for ($i = 0; $i <= 62; $i++) {
            $jour = $base->copy()->startOfDay()->addDays($i)->setTime($h, $m);
            if ($jour->lte($base)) {
                continue;
            }
            $retenu = match ($p->frequence) {
                SauvegardePolitique::HEBDOMADAIRE => in_array($jour->dayOfWeekIso, array_map('intval', $p->jours ?? []), true),
                SauvegardePolitique::MENSUELLE => $jour->day === (int) $p->jour_du_mois,
                default => true,
            };
            if ($retenu) {
                return $jour;
            }
        }

        throw new SauvegardeException("Politique « {$p->nom} » : aucune échéance calculable (jours ou jour du mois invalides).");
    }

    /** Règles de saisie d'une politique (interface et contrôles). */
    public static function regles(?int $ignorer = null): array
    {
        return [
            'nom' => ['required', 'string', 'max:100', \Illuminate\Validation\Rule::unique('sauvegarde_politiques', 'nom')->ignore($ignorer)],
            'frequence' => ['required', \Illuminate\Validation\Rule::in(array_keys(SauvegardePolitique::FREQUENCES))],
            'jours' => ['required_if:frequence,'.SauvegardePolitique::HEBDOMADAIRE, 'array'],
            'jours.*' => ['integer', 'between:1,7'],
            'jour_du_mois' => ['required_if:frequence,'.SauvegardePolitique::MENSUELLE, 'nullable', 'integer', 'between:1,28'],
            'heure' => ['required', 'date_format:H:i'],
            'conserver_quotidiennes' => ['required', 'integer', 'between:0,365'],
            'conserver_hebdomadaires' => ['required', 'integer', 'between:0,260'],
            'conserver_mensuelles' => ['required', 'integer', 'between:0,120'],
            'duree_max_jours' => ['nullable', 'integer', 'between:1,3650'],
            'active' => ['nullable', 'boolean'],
        ];
    }

    public const MESSAGES = [
        'nom.required' => 'Le nom de la politique est obligatoire.',
        'nom.unique' => 'Une politique porte déjà ce nom.',
        'frequence.required' => 'La fréquence est obligatoire.',
        'frequence.in' => 'Fréquence invalide.',
        'jours.required_if' => 'Choisissez au moins un jour pour une politique hebdomadaire.',
        'jours.*.between' => 'Jour invalide.',
        'jour_du_mois.required_if' => 'Indiquez le jour du mois (1 à 28) pour une politique mensuelle.',
        'jour_du_mois.between' => 'Le jour du mois doit être compris entre 1 et 28.',
        'heure.required' => 'L’heure est obligatoire.',
        'heure.date_format' => 'L’heure doit être au format HH:MM.',
        'conserver_quotidiennes.between' => 'Nombre de sauvegardes quotidiennes invalide (0 à 365).',
        'conserver_hebdomadaires.between' => 'Nombre de sauvegardes hebdomadaires invalide (0 à 260).',
        'conserver_mensuelles.between' => 'Nombre de sauvegardes mensuelles invalide (0 à 120).',
        'duree_max_jours.between' => 'Durée maximale invalide (1 à 3 650 jours).',
    ];
}

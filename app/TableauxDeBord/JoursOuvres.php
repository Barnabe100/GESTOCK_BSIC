<?php

namespace App\TableauxDeBord;

use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;

/**
 * Q4 (décision validée) : jours ouvrés du lundi au vendredi.
 *
 * Nombre de jours ouvrés ÉCOULÉS depuis le départ : jours du lundi au
 * vendredi strictement postérieurs au jour de départ, jusqu'au jour de fin
 * inclus. Exemples : départ le lundi, lu le jeudi : 3 ; départ le vendredi,
 * lu le lundi : 1 ; départ le samedi, lu le dimanche : 0.
 *
 * Conséquence : le compteur n'augmente jamais un samedi ni un dimanche ; une
 * demande qui n'était pas en retard le vendredi ne le devient pas le
 * week-end.
 *
 * Jours fériés : aucun calendrier n'existe dans GESTOK ; ils ne sont pas
 * déduits (aucun mécanisme n'est inventé).
 */
final class JoursOuvres
{
    public static function ecoules(CarbonInterface $depart, ?CarbonInterface $fin = null): int
    {
        $jour = Carbon::parse($depart)->startOfDay();
        $fin = Carbon::parse($fin ?? now())->startOfDay();

        if ($fin->lte($jour)) {
            return 0;
        }

        $jours = 0;
        $jour = $jour->copy()->addDay();

        while ($jour->lte($fin)) {
            if (! $jour->isWeekend()) {
                $jours++;
            }
            $jour->addDay();
        }

        return $jours;
    }
}

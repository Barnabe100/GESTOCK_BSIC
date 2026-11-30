<?php

namespace App\TableauxDeBord;

use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;

/**
 * Q4 (décisions validées) : jours ouvrés = du lundi au vendredi, hors jours
 * fériés du Burkina Faso configurés (App\TableauxDeBord\JoursFeries).
 *
 * Nombre de jours ouvrés ÉCOULÉS depuis le départ : jours ouvrés strictement
 * postérieurs au jour de départ, jusqu'au jour de fin inclus. Exemples :
 * départ le lundi, lu le jeudi : 3 ; départ le vendredi, lu le lundi : 1 ;
 * départ le samedi, lu le dimanche : 0.
 *
 * - Le compteur n'augmente jamais un samedi, un dimanche ni un jour férié.
 * - Un jour férié tombant un samedi ou un dimanche n'est retiré qu'une fois
 *   (il n'était déjà pas compté).
 * - Année sans calendrier (ou incomplète) : seules les dates configurées
 *   sont exclues ; la lacune est signalée dans le journal de l'application.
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

        JoursFeries::signalerLesLacunes($jour, $fin);
        $feries = JoursFeries::dates();

        $jours = 0;
        $jour = $jour->copy()->addDay();

        while ($jour->lte($fin)) {
            if (self::estOuvre($jour, $feries)) {
                $jours++;
            }
            $jour->addDay();
        }

        return $jours;
    }

    /** @param  array<string, string>|null  $feries  dates fériées (lues dans la configuration si absent) */
    public static function estOuvre(CarbonInterface $jour, ?array $feries = null): bool
    {
        return ! $jour->isWeekend() && ! isset(($feries ?? JoursFeries::dates())[$jour->format('Y-m-d')]);
    }
}

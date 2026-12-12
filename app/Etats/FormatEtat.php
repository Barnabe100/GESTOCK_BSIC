<?php

namespace App\Etats;

use Carbon\Carbon;
use Carbon\CarbonInterface;

/**
 * Présentation commune des états PDF : dates jj/MM/AAAA, montants et CMUP.
 * Seule la présentation change : les dates enregistrées restent intactes.
 */
final class FormatEtat
{
    /** Date au format français jj/MM/AAAA (chaîne vide si absente ou invalide). */
    public static function date($valeur): string
    {
        $date = self::carbon($valeur);

        return $date ? $date->format('d/m/Y') : '';
    }

    public static function carbon($valeur): ?CarbonInterface
    {
        if ($valeur === null || $valeur === '') {
            return null;
        }
        if ($valeur instanceof CarbonInterface) {
            return $valeur;
        }
        try {
            return Carbon::parse($valeur);
        } catch (\Throwable) {
            return null;
        }
    }

    /** Sous-titre de période : « DU 01/01/2026 AU 30/06/2026 ». */
    public static function periode($debut, $fin): string
    {
        return 'DU '.self::date($debut).' AU '.self::date($fin);
    }

    /** Montant en francs : 4 500 (« — » si non déterminable). */
    public static function montant(?float $valeur): string
    {
        return $valeur === null ? '—' : number_format($valeur, 0, ',', ' ');
    }

    /** CMUP : 1 666,67 (« — » si non déterminable). */
    public static function cmup(?float $valeur): string
    {
        return $valeur === null ? '—' : number_format($valeur, 2, ',', ' ');
    }

    /** Quantité entière : 1 250 ; cellule vide si non renseignée (comme l'Excel). */
    public static function quantite($valeur): string
    {
        return $valeur === null || $valeur === '' ? '' : number_format((float) $valeur, 0, ',', ' ');
    }
}

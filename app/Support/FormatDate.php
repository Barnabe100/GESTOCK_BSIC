<?php

namespace App\Support;

use Carbon\Carbon;
use Carbon\CarbonInterface;

/**
 * A2 : format unique d'AFFICHAGE des dates dans toute l'application
 * (jj-mm-aaaa, et jj-mm-aaaa HH:mm lorsque l'heure est utile).
 *
 * Seul l'affichage change : les dates enregistrées, les valeurs des champs
 * HTML de type date (AAAA-MM-JJ), les filtres, les tris et les requêtes ne
 * passent jamais par cette classe. Dans les vues : @dateJour($valeur) et
 * @dateHeure($valeur).
 */
final class FormatDate
{
    public const JOUR = 'd-m-Y';

    public const JOUR_HEURE = 'd-m-Y H:i';

    /** Format des vraies dates Excel (cellules numériques, triables et filtrables). */
    public const EXCEL = 'dd-mm-yyyy';

    public static function carbon($valeur): ?CarbonInterface
    {
        if ($valeur === null || $valeur === '') {
            return null;
        }
        if ($valeur instanceof CarbonInterface) {
            return $valeur;
        }
        if ($valeur instanceof \DateTimeInterface) {
            return Carbon::instance($valeur);
        }
        try {
            return Carbon::parse($valeur);
        } catch (\Throwable) {
            return null;
        }
    }

    /** jj-mm-aaaa ; $vide si la date est absente ou invalide. */
    public static function jour($valeur, string $vide = '—'): string
    {
        $date = self::carbon($valeur);

        return $date ? $date->format(self::JOUR) : $vide;
    }

    /**
     * Vraie date Excel (nombre de série), à présenter avec le format EXCEL ;
     * null si la date est absente ou invalide (cellule laissée vide).
     */
    public static function excel($valeur): ?float
    {
        $date = self::carbon($valeur);

        return $date ? (float) \PhpOffice\PhpSpreadsheet\Shared\Date::PHPToExcel($date->copy()->startOfDay()) : null;
    }

    /**
     * jj-mm-aaaa HH:mm ; $vide si la date est absente ou invalide.
     *
     * Une valeur SANS heure (date seule « AAAA-MM-JJ », par exemple une
     * colonne de type DATE) est affichée sans heure : aucune heure n'est
     * jamais fabriquée (auparavant « 00:00 »).
     */
    public static function jourHeure($valeur, string $vide = '—'): string
    {
        if (self::estDateSeule($valeur)) {
            return self::jour($valeur, $vide);
        }
        $date = self::carbon($valeur);

        return $date ? $date->format(self::JOUR_HEURE) : $vide;
    }

    /** Valeur textuelle « AAAA-MM-JJ » sans composante horaire. */
    public static function estDateSeule($valeur): bool
    {
        return is_string($valeur) && preg_match('/^\d{4}-\d{2}-\d{2}$/', trim($valeur)) === 1;
    }
}

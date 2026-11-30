<?php

namespace App\TableauxDeBord;

use Carbon\CarbonInterface;
use Illuminate\Support\Facades\Log;

/**
 * Jours fériés du Burkina Faso (décision validée du 30/11/2026), lus dans
 * config/tableaux_de_bord.php, clé « jours_feries ».
 *
 * - Aucune date n'est calculée : la liste annuelle est tenue à la main à
 *   partir des dates officiellement publiées.
 * - Une entrée mal formée (date invalide, ou date d'une autre année que
 *   celle sous laquelle elle est rangée) est ignorée et signalée.
 * - Une année absente, ou marquée incomplète, est signalée dans le journal de
 *   l'application ; seules les dates présentes sont alors exclues.
 */
final class JoursFeries
{
    /** Années déjà signalées pendant la requête (une seule alerte par année). */
    private static array $signalees = [];

    /**
     * Dates fériées valides de la configuration.
     *
     * @return array<string, string> « AAAA-MM-JJ » => libellé
     */
    public static function dates(): array
    {
        return self::lire()['dates'];
    }

    /** @return list<string> entrées ignorées, décrites */
    public static function anomalies(): array
    {
        return self::lire()['anomalies'];
    }

    public static function estFerie(CarbonInterface $jour): bool
    {
        return isset(self::dates()[$jour->format('Y-m-d')]);
    }

    /** L'année est-elle configurée ET déclarée complète ? */
    public static function calendrierComplet(int $annee): bool
    {
        $annees = config('tableaux_de_bord.jours_feries', []);

        return is_array($annees) && isset($annees[$annee]) && is_array($annees[$annee]) && ($annees[$annee]['complet'] ?? false) === true;
    }

    /**
     * Signale (journal de l'application, niveau avertissement) chaque année
     * de la période dont le calendrier est absent ou incomplet, et les
     * entrées ignorées. Aucune interruption du calcul.
     */
    public static function signalerLesLacunes(CarbonInterface $debut, CarbonInterface $fin): void
    {
        for ($annee = (int) $debut->format('Y'); $annee <= (int) $fin->format('Y'); $annee++) {
            if (! self::calendrierComplet($annee) && ! isset(self::$signalees[$annee])) {
                self::$signalees[$annee] = true;
                Log::warning("Calendrier des jours fériés {$annee} absent ou incomplet (config/tableaux_de_bord.php) : seules les dates configurées sont exclues des délais.");
            }
        }

        foreach (self::anomalies() as $anomalie) {
            if (! isset(self::$signalees[$anomalie])) {
                self::$signalees[$anomalie] = true;
                Log::warning("Jour férié ignoré (config/tableaux_de_bord.php) : {$anomalie}.");
            }
        }
    }

    /** Réinitialise les signalements (tests). */
    public static function oublierLesSignalements(): void
    {
        self::$signalees = [];
    }

    /** @return array{dates: array<string, string>, anomalies: list<string>} */
    private static function lire(): array
    {
        $dates = [];
        $anomalies = [];
        $annees = config('tableaux_de_bord.jours_feries', []);

        foreach (is_array($annees) ? $annees : [] as $annee => $definition) {
            $liste = is_array($definition) ? ($definition['dates'] ?? []) : [];

            foreach (is_array($liste) ? $liste : [] as $date => $libelle) {
                $date = (string) $date;
                $valide = preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $date, $m) === 1
                    && checkdate((int) $m[2], (int) $m[3], (int) $m[1])
                    && (int) $m[1] === (int) $annee;

                if ($valide) {
                    $dates[$date] = (string) $libelle;
                } else {
                    $anomalies[] = "« {$date} » rangée sous {$annee}";
                }
            }
        }

        return ['dates' => $dates, 'anomalies' => $anomalies];
    }
}

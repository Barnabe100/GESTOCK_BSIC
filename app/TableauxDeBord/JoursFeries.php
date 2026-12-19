<?php

namespace App\TableauxDeBord;

use Carbon\CarbonInterface;
use Illuminate\Support\Facades\Log;

/**
 * Jours fériés du Burkina Faso (décision validée du 30/11/2026).
 *
 * Lot JF (JF-5) : la liste est lue dans la BASE (paramétrage des jours fériés,
 * réservé à l'Admin et au SuperAdmin), source de vérité unique, par
 * LectureJoursFeries. La configuration n'en est plus que la reprise initiale.
 *
 * - Aucune date n'est calculée : la liste est tenue à partir des dates
 *   officiellement publiées. Seuls les jours fériés actifs comptent ; un jour
 *   désactivé est conservé mais n'est plus exclu des délais.
 * - Une année absente, ou non déclarée complète, est signalée dans le journal
 *   de l'application ; seules les dates présentes sont alors exclues.
 * - Les dates sont contrôlées à la saisie (date réelle, unique) : plus aucune
 *   entrée mal formée n'est possible.
 */
final class JoursFeries
{
    /** Années déjà signalées pendant la requête (une seule alerte par année). */
    private static array $signalees = [];

    /**
     * Dates fériées actives.
     *
     * @return array<string, string> « AAAA-MM-JJ » => libellé
     */
    public static function dates(): array
    {
        return app(LectureJoursFeries::class)->dates();
    }

    /**
     * Entrées ignorées : plus aucune depuis la base (dates contrôlées à la
     * saisie). Conservé pour les appelants existants.
     *
     * @return list<string>
     */
    public static function anomalies(): array
    {
        return [];
    }

    public static function estFerie(CarbonInterface $jour): bool
    {
        return isset(self::dates()[$jour->format('Y-m-d')]);
    }

    /** L'année est-elle paramétrée ET déclarée complète ? */
    public static function calendrierComplet(int $annee): bool
    {
        return app(LectureJoursFeries::class)->calendrierComplet($annee);
    }

    /**
     * Signale (journal de l'application, niveau avertissement) chaque année
     * de la période dont le calendrier est absent ou incomplet. Aucune
     * interruption du calcul.
     */
    public static function signalerLesLacunes(CarbonInterface $debut, CarbonInterface $fin): void
    {
        for ($annee = (int) $debut->format('Y'); $annee <= (int) $fin->format('Y'); $annee++) {
            if (! self::calendrierComplet($annee) && ! isset(self::$signalees[$annee])) {
                self::$signalees[$annee] = true;
                Log::warning("Calendrier des jours fériés {$annee} absent ou incomplet (paramétrage des jours fériés) : seules les dates enregistrées sont exclues des délais.");
            }
        }
    }

    /** Réinitialise les signalements (tests). */
    public static function oublierLesSignalements(): void
    {
        self::$signalees = [];
    }
}

<?php

namespace App\Parametrage;

use App\Models\CalendrierJoursFeries;
use App\Models\HistoriqueJourFerie;
use App\Models\JourFerie;
use App\Models\User;
use App\TableauxDeBord\LectureJoursFeries;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Lot JF : paramétrage des jours fériés (droits vérifiés par l'appelant :
 * capacité gerer-jours-feries, Admin et SuperAdmin, JF-1).
 *
 * - Création, modification (date, libellé) et désactivation, chacune tracée
 *   dans historique_jours_feries (avant, après, motif, auteur).
 * - JF-2 : jamais de suppression ; la désactivation exige un motif et
 *   conserve l'enregistrement. Un jour désactivé n'est plus exclu des délais
 *   et n'est modifiable qu'après réactivation (motif obligatoire, arbitrage
 *   du 19/12/2026).
 * - JF-3 : toute opération qui porte sur une date passée (date actuelle ou
 *   nouvelle date antérieure à aujourd'hui), y compris l'AJOUT rétroactif
 *   d'un jour férié oublié (arbitrage du 19/12/2026), exige un motif. Les indicateurs
 *   de délais étant calculés à l'affichage, ils suivent le calendrier à jour :
 *   aucune donnée enregistrée n'est recalculée ni réécrite.
 * - JF-4 : « année complète » garde sa signification (toutes les dates de
 *   l'année connues) ; seul l'Admin ou le SuperAdmin la déclare.
 * - Une date ne figure qu'une fois (contrainte unique).
 */
final class GestionJoursFeries
{
    public const AVERTISSEMENT_DATE_PASSEE = 'Cette opération porte sur une date passée : les indicateurs de délais (alertes de retard, '
        .'délai moyen de décision) sont recalculés à l’affichage avec le calendrier à jour. Aucune donnée enregistrée n’est modifiée.';

    public function __construct(private LectureJoursFeries $lecture)
    {
    }

    public function creer(User $par, string $date, string $libelle, ?string $motif): JourFerie
    {
        $date = $this->date($date);
        $libelle = $this->libelle($libelle);
        $motif = $this->texte($motif);
        $this->exigerMotifSiPasse([$date], $motif);

        return $this->ecrire(function () use ($par, $date, $libelle, $motif) {
            $this->exigerDateLibre($date);
            $jour = JourFerie::create(['date' => $date, 'libelle' => $libelle, 'actif' => true, 'cree_par' => $par->id]);
            $this->assurerAnnee((int) substr($date, 0, 4));
            $this->tracer($jour, 'creation', null, $this->instantane($jour), $motif, $par);

            return $jour;
        });
    }

    public function modifier(JourFerie $jour, User $par, string $date, string $libelle, ?string $motif): JourFerie
    {
        $date = $this->date($date);
        $libelle = $this->libelle($libelle);
        $motif = $this->texte($motif);

        return $this->ecrire(function () use ($jour, $par, $date, $libelle, $motif) {
            $jour = JourFerie::whereKey($jour->id)->lockForUpdate()->firstOrFail();
            if (! $jour->actif) {
                throw ValidationException::withMessages(['date' => 'Ce jour férié est désactivé : réactivez-le avant de le modifier.']);
            }
            $ancienneDate = $jour->date->format('Y-m-d');
            if ($ancienneDate === $date && $jour->libelle === $libelle) {
                throw ValidationException::withMessages(['libelle' => 'Aucune modification : la date et le libellé sont identiques.']);
            }
            $this->exigerMotifSiPasse([$ancienneDate, $date], $motif);
            if ($ancienneDate !== $date) {
                $this->exigerDateLibre($date);
            }

            $avant = $this->instantane($jour);
            $jour->update(['date' => $date, 'libelle' => $libelle]);
            $this->assurerAnnee((int) substr($date, 0, 4));
            $this->tracer($jour, 'modification', $avant, $this->instantane($jour->fresh()), $motif, $par);

            return $jour->fresh();
        });
    }

    public function desactiver(JourFerie $jour, User $par, ?string $motif): JourFerie
    {
        $motif = $this->texte($motif);
        if ($motif === null) {
            throw ValidationException::withMessages(['motif' => 'Le motif de la désactivation est obligatoire.']);
        }

        return $this->ecrire(function () use ($jour, $par, $motif) {
            $jour = JourFerie::whereKey($jour->id)->lockForUpdate()->firstOrFail();
            if (! $jour->actif) {
                throw ValidationException::withMessages(['motif' => 'Ce jour férié est déjà désactivé.']);
            }

            $avant = $this->instantane($jour);
            $jour->update(['actif' => false, 'desactive_le' => now(), 'desactive_par' => $par->id, 'motif_desactivation' => $motif]);
            $this->tracer($jour, 'desactivation', $avant, $this->instantane($jour->fresh()), $motif, $par);

            return $jour->fresh();
        });
    }

    /**
     * Arbitrage du 19/12/2026 (option A) : réactivation d'un jour férié
     * désactivé, avec motif obligatoire. Le même enregistrement est réactivé
     * (aucune nouvelle entrée) ; le motif de la désactivation initiale est
     * conservé et l'historique reçoit une nouvelle trace, sans modifier les
     * précédentes. La date redevient exclue des délais.
     */
    public function reactiver(JourFerie $jour, User $par, ?string $motif): JourFerie
    {
        $motif = $this->texte($motif);
        if ($motif === null) {
            throw ValidationException::withMessages(['motif' => 'Le motif de la réactivation est obligatoire.']);
        }

        return $this->ecrire(function () use ($jour, $par, $motif) {
            $jour = JourFerie::whereKey($jour->id)->lockForUpdate()->firstOrFail();
            if ($jour->actif) {
                throw ValidationException::withMessages(['motif' => 'Ce jour férié est déjà actif.']);
            }
            // Aucun autre jour férié actif à la même date (la date est unique ;
            // contrôle explicite, sous verrou).
            $conflit = JourFerie::whereDate('date', $jour->date->format('Y-m-d'))->where('id', '!=', $jour->id)
                ->where('actif', true)->lockForUpdate()->exists();
            if ($conflit) {
                throw ValidationException::withMessages(['motif' => 'Un autre jour férié actif existe déjà à cette date.']);
            }

            $avant = $this->instantane($jour);
            // Seul l'état actif change : la date, l'auteur et le motif de la
            // désactivation initiale restent enregistrés.
            $jour->update(['actif' => true]);
            $this->assurerAnnee((int) $jour->date->format('Y'));
            $this->tracer($jour, 'reactivation', $avant, $this->instantane($jour->fresh()), $motif, $par);

            return $jour->fresh();
        });
    }

    public function definirAnneeComplete(int $annee, bool $complet, User $par, ?string $motif): CalendrierJoursFeries
    {
        if ($annee < 2000 || $annee > 2100) {
            throw ValidationException::withMessages(['annee' => 'Année invalide.']);
        }
        $motif = $this->texte($motif);

        return $this->ecrire(function () use ($annee, $complet, $par, $motif) {
            $calendrier = $this->assurerAnnee($annee, true);
            if ($calendrier->complet === $complet) {
                throw ValidationException::withMessages(['annee' => $complet ? "L’année {$annee} est déjà déclarée complète." : "L’année {$annee} est déjà déclarée incomplète."]);
            }

            $calendrier->update(['complet' => $complet]);
            HistoriqueJourFerie::create(['jour_ferie_id' => null, 'annee' => $annee, 'action' => $complet ? 'annee_complete' : 'annee_incomplete',
                'avant' => ['complet' => ! $complet], 'apres' => ['complet' => $complet], 'motif' => $motif, 'effectue_par' => $par->id]);

            return $calendrier->fresh();
        });
    }

    /** L'opération porte-t-elle sur une date passée (avertissement JF-3) ? */
    public static function portePasse(array $dates): bool
    {
        $aujourdhui = now()->toDateString();

        return collect($dates)->filter()->contains(fn ($d) => Carbon::parse($d)->toDateString() < $aujourdhui);
    }

    /* ------------------------------------------------------------------
     | Outils
     * ------------------------------------------------------------------ */

    private function ecrire(\Closure $operation): mixed
    {
        try {
            return DB::transaction($operation, 3);
        } finally {
            $this->lecture->oublier();
        }
    }

    private function date(string $date): string
    {
        $date = trim($date);
        if (preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $date, $m) !== 1 || ! checkdate((int) $m[2], (int) $m[3], (int) $m[1])) {
            throw ValidationException::withMessages(['date' => 'La date est invalide.']);
        }
        if ((int) $m[1] < 2000 || (int) $m[1] > 2100) {
            throw ValidationException::withMessages(['date' => 'L’année de la date est invalide.']);
        }

        return $date;
    }

    private function libelle(string $libelle): string
    {
        $libelle = trim($libelle);
        if ($libelle === '') {
            throw ValidationException::withMessages(['libelle' => 'Le libellé est obligatoire.']);
        }
        if (mb_strlen($libelle) > 150) {
            throw ValidationException::withMessages(['libelle' => 'Le libellé ne doit pas dépasser 150 caractères.']);
        }

        return $libelle;
    }

    private function texte(?string $valeur): ?string
    {
        $valeur = trim((string) $valeur);

        return $valeur === '' ? null : $valeur;
    }

    private function exigerMotifSiPasse(array $dates, ?string $motif): void
    {
        if ($motif === null && self::portePasse($dates)) {
            throw ValidationException::withMessages(['motif' => 'Un motif est obligatoire pour une opération qui porte sur une date passée.']);
        }
    }

    private function exigerDateLibre(string $date): void
    {
        $existant = JourFerie::whereDate('date', $date)->lockForUpdate()->first();
        if ($existant !== null) {
            throw ValidationException::withMessages(['date' => $existant->actif
                ? 'Un jour férié est déjà enregistré à cette date.'
                : 'Un jour férié désactivé est déjà enregistré à cette date : réactivez-le plutôt que d’en créer un nouveau.']);
        }
    }

    private function assurerAnnee(int $annee, bool $verrouiller = false): CalendrierJoursFeries
    {
        $calendrier = CalendrierJoursFeries::where('annee', $annee)->when($verrouiller, fn ($q) => $q->lockForUpdate())->first();

        return $calendrier ?? CalendrierJoursFeries::create(['annee' => $annee, 'complet' => false]);
    }

    private function instantane(JourFerie $jour): array
    {
        return array_filter([
            'date' => $jour->date->format('Y-m-d'),
            'libelle' => $jour->libelle,
            'actif' => (bool) $jour->actif,
            'motif_desactivation' => $jour->motif_desactivation,
        ], fn ($v) => $v !== null);
    }

    private function tracer(JourFerie $jour, string $action, ?array $avant, ?array $apres, ?string $motif, User $par): void
    {
        HistoriqueJourFerie::create(['jour_ferie_id' => $jour->id, 'annee' => (int) $jour->date->format('Y'), 'action' => $action,
            'avant' => $avant, 'apres' => $apres, 'motif' => $motif, 'effectue_par' => $par->id]);
    }
}

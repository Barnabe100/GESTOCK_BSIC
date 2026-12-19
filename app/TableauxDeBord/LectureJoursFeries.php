<?php

namespace App\TableauxDeBord;

use App\Models\CalendrierJoursFeries;
use App\Models\JourFerie;

/**
 * Lot JF (JF-5) : lecture UNIQUE des jours fériés, depuis la base (source de
 * vérité). Une seule instance par application (AppServiceProvider) : la liste
 * est lue une fois par requête, puis réutilisée par tous les calculs de jours
 * ouvrés ; toute écriture du paramétrage l'oublie (GestionJoursFeries).
 */
final class LectureJoursFeries
{
    /** @var array<string, string>|null « AAAA-MM-JJ » => libellé */
    private ?array $dates = null;

    /** @var array<int, bool>|null année => complet */
    private ?array $annees = null;

    /** @return array<string, string> jours fériés ACTIFS, « AAAA-MM-JJ » => libellé */
    public function dates(): array
    {
        return $this->dates ??= JourFerie::where('actif', true)->orderBy('date')->get(['date', 'libelle'])
            ->mapWithKeys(fn (JourFerie $j) => [$j->date->format('Y-m-d') => (string) $j->libelle])
            ->all();
    }

    public function calendrierComplet(int $annee): bool
    {
        $this->annees ??= CalendrierJoursFeries::pluck('complet', 'annee')->map(fn ($c) => (bool) $c)->all();

        return $this->annees[$annee] ?? false;
    }

    public function oublier(): void
    {
        $this->dates = null;
        $this->annees = null;
    }
}

<?php

namespace App\TableauxDeBord\Espaces;

use App\Models\Inventaire;
use App\Models\User;
use Illuminate\Http\Request;

/**
 * D-01d : tableau de bord du ControleurStock (nouvel espace, indépendant des
 * espaces existants). Inventaires en cours, rejetés à reprendre et derniers
 * inventaires validés. Lecture seule : les actions restent celles du module
 * Inventaire, avec ses contrôles.
 */
final class ControleurStock implements Espace
{
    public function donnees(User $u, Request $requete): array
    {
        $ouverts = Inventaire::withCount(['lignes', 'lignes as comptees_count' => fn ($q) => $q->where('statut_comptage', '!=', 'NON_COMPTE')])
            ->whereIn('statut', [Inventaire::BROUILLON, Inventaire::EN_COMPTAGE, Inventaire::REJETE, Inventaire::A_VALIDER])
            ->orderBy('date_fin')->orderBy('id')->get();

        return [
            'indicateurs' => [
                'brouillons' => $ouverts->where('statut', Inventaire::BROUILLON)->count(),
                'en_comptage' => $ouverts->where('statut', Inventaire::EN_COMPTAGE)->count(),
                'rejetes' => $ouverts->where('statut', Inventaire::REJETE)->count(),
                'a_valider' => $ouverts->where('statut', Inventaire::A_VALIDER)->count(),
            ],
            'ouverts' => $ouverts->map(fn (Inventaire $i) => [
                'ulid' => $i->ulid, 'reference' => $i->reference, 'type' => $i->libelleType(), 'statut' => $i->libelleStatut(),
                'comptees' => (int) $i->comptees_count, 'total' => (int) $i->lignes_count, 'date_fin' => $i->date_fin,
            ])->all(),
            'valides' => Inventaire::where('statut', Inventaire::VALIDE)->orderByDesc('valide_le')->take(5)->get()
                ->map(fn (Inventaire $i) => ['ulid' => $i->ulid, 'reference' => $i->reference, 'valide_le' => $i->valide_le])->all(),
        ];
    }

    /** Compteur : inventaires rejetés à reprendre. */
    public function compteur(User $u): ?int
    {
        return Inventaire::where('statut', Inventaire::REJETE)->count() ?: null;
    }
}

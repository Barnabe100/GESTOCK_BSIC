<?php

namespace App\TableauxDeBord\Espaces;

use App\Inventaires\Perimetre;
use App\Models\Inventaire;
use App\Models\User;
use Illuminate\Http\Request;

/**
 * D-01d : tableau de bord du ValidateurInventaire (nouvel espace,
 * indépendant). Inventaires à examiner, en signalant ceux auxquels
 * l'utilisateur a participé (il ne peut pas les décider : non-auto-validation).
 */
final class ValidateurInventaire implements Espace
{
    public function donnees(User $u, Request $requete): array
    {
        $aExaminer = Inventaire::withCount('lignes')->where('statut', Inventaire::A_VALIDER)->orderBy('soumis_le')->orderBy('id')->get();
        $lignes = $aExaminer->map(fn (Inventaire $i) => [
            'ulid' => $i->ulid, 'reference' => $i->reference, 'type' => $i->libelleType(), 'articles' => (int) $i->lignes_count,
            'soumis_le' => $i->soumis_le, 'participe' => Perimetre::aParticipe($u, $i),
        ]);

        return [
            'indicateurs' => [
                'a_examiner' => $lignes->where('participe', false)->count(),
                'non_decidables' => $lignes->where('participe', true)->count(),
                'valides_mois' => Inventaire::where('statut', Inventaire::VALIDE)->where('valide_le', '>=', now()->startOfMonth())->count(),
            ],
            'a_examiner' => $lignes->all(),
        ];
    }

    /** Compteur : inventaires que l'utilisateur peut décider. */
    public function compteur(User $u): ?int
    {
        $n = Inventaire::where('statut', Inventaire::A_VALIDER)->get()->reject(fn (Inventaire $i) => Perimetre::aParticipe($u, $i))->count();

        return $n ?: null;
    }
}

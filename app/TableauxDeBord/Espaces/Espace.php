<?php

namespace App\TableauxDeBord\Espaces;

use App\Models\User;
use Illuminate\Http\Request;

/**
 * Espace de tableau de bord d'un rôle. Appelé UNIQUEMENT après le contrôle
 * App\TableauxDeBord\Espaces::autorise (rôle et capacités) : il ne calcule
 * que les données de son profil.
 */
interface Espace
{
    /** Données de l'espace (seules ces données sont transmises à la vue). */
    public function donnees(User $utilisateur, Request $requete): array;

    /** Compteur d'alerte affiché sur l'onglet de l'espace (null : aucun). */
    public function compteur(User $utilisateur): ?int;
}

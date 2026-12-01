<?php

namespace App\TableauxDeBord\Espaces;

use App\Models\User;
use App\TableauxDeBord\Administration;
use Illuminate\Http\Request;

/**
 * Tableau de bord de l'Admin (E1 à E8, Q2, P-ADM).
 *
 * Comptes, remplacements temporaires et organisation UNIQUEMENT. Aucune
 * synthèse des demandes, des commandes, des états ni des montants, même non
 * cliquable ; pas d'état des protections en base ; pas de graphique ; pas
 * d'historique des blocages ; diagnostics reportés.
 */
final class Admin implements Espace
{
    public function donnees(User $u, Request $requete): array
    {
        return [
            'comptes' => Administration::comptes(),
            'remplacements' => Administration::remplacementsApercu(),
            'structure' => Administration::structure(),
            'actions' => Administration::dernieresActions(),
            'totaux' => ['actions' => Administration::nombreActions()],
        ];
    }

    /** Compteur : remplacements officiels en vigueur expirant bientôt. */
    public function compteur(User $u): ?int
    {
        return count(Administration::remplacements()['expirant']) ?: null;
    }
}

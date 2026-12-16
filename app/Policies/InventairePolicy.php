<?php

namespace App\Policies;

use App\Inventaires\Perimetre;
use App\Models\Inventaire;
use App\Models\User;

/**
 * Droits sur les inventaires (contrôlés côté serveur sur chaque route).
 *
 * - piloter : ControleurStock (rôle ET permission gerer-inventaires), sur
 *   tout inventaire non clos, créé par lui ou par un collègue (C-C) ;
 * - decider : ValidateurInventaire (rôle ET permission valider-inventaires),
 *   inventaire à valider, jamais s'il y a participé (non-auto-validation) ;
 * - view : périmètres de App\Inventaires\Perimetre.
 *
 * Les gardes d'état précises (statut attendu) sont revérifiées sous verrou
 * par App\Inventaires\GestionInventaires.
 */
class InventairePolicy
{
    public function viewAny(User $user): bool
    {
        return Perimetre::accedeAuModule($user);
    }

    public function view(User $user, Inventaire $inventaire): bool
    {
        return Perimetre::peutConsulter($user, $inventaire);
    }

    public function create(User $user): bool
    {
        return Perimetre::estControleur($user);
    }

    /** C-C : tout ControleurStock, sur tout inventaire non clos (y compris créé par un collègue). */
    public function piloter(User $user, Inventaire $inventaire): bool
    {
        return Perimetre::estControleur($user) && $inventaire->estOuvert();
    }

    public function decider(User $user, Inventaire $inventaire): bool
    {
        return Perimetre::estValidateur($user)
            && $inventaire->statut === Inventaire::A_VALIDER
            && ! Perimetre::aParticipe($user, $inventaire);
    }
}

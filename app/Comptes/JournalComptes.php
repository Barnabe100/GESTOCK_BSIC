<?php

namespace App\Comptes;

use App\Models\HistoriqueCompte;
use App\Models\User;

/**
 * Lot L1 (C6) : point d'écriture unique du journal des opérations sensibles
 * sur les comptes. Ne contient jamais de mot de passe ni de secret.
 */
class JournalComptes
{
    public function consigner(User $compte, string $action, ?User $par = null, ?array $donnees = null, ?string $motif = null): HistoriqueCompte
    {
        $par ??= auth()->user();

        return HistoriqueCompte::create([
            'user_id' => $compte->id,
            'compte_libelle' => trim(($compte->prenom ?? '').' '.$compte->name).' <'.$compte->email.'>',
            'action' => $action,
            'donnees' => $donnees,
            'motif' => $motif,
            'effectue_par' => $par?->id,
            'auteur' => $par ? trim(($par->prenom ?? '').' '.$par->name) : null,
            'created_at' => now(),
        ]);
    }
}

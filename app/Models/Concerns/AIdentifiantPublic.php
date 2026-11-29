<?php

namespace App\Models\Concerns;

use Illuminate\Database\Eloquent\Concerns\HasUlids;

/**
 * Évolution du module Demandes, lot 3 (D11) : identifiant public ULID.
 *
 * - La clé primaire numérique reste la clé interne : relations, clés
 *   étrangères et requêtes existantes sont inchangées (uniqueIds() ne contient
 *   PAS la clé primaire, qui reste auto-incrémentée).
 * - La colonne `ulid` est remplie automatiquement à la création et sert de clé
 *   de route : route('…', $modele) produit l'URL avec l'ULID.
 * - L'ULID n'est PAS une protection : chaque accès reste soumis aux politiques
 *   et contrôles serveur existants (D15).
 */
trait AIdentifiantPublic
{
    use HasUlids;

    public function uniqueIds(): array
    {
        return ['ulid'];
    }

    public function getRouteKeyName(): string
    {
        return 'ulid';
    }
}

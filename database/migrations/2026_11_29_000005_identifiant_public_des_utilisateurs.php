<?php

use App\Support\IdentifiantsPublics;
use Illuminate\Database\Migrations\Migration;

/**
 * Lot 3, module 4 (D11, D13) : identifiant public ULID des comptes
 * utilisateurs. Additif : la clé primaire reste la clé de toutes les relations
 * (demandes, rôles, historiques, sessions) et de l'authentification.
 */
return new class extends Migration
{
    public function up(): void
    {
        IdentifiantsPublics::ajouter('users');
    }

    public function down(): void
    {
        IdentifiantsPublics::retirer('users');
    }
};

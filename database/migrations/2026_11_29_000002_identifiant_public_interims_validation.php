<?php

use App\Support\IdentifiantsPublics;
use Illuminate\Database\Migrations\Migration;

/**
 * Lot 3, module 1 (D11, D13) : identifiant public ULID des remplacements
 * temporaires. Additif : la clé primaire et les relations sont inchangées.
 */
return new class extends Migration
{
    public function up(): void
    {
        IdentifiantsPublics::ajouter('interims_validation');
    }

    public function down(): void
    {
        IdentifiantsPublics::retirer('interims_validation');
    }
};

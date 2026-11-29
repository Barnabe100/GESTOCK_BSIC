<?php

use App\Support\IdentifiantsPublics;
use Illuminate\Database\Migrations\Migration;

/**
 * Lot 3, module 3 (D11, D13) : identifiant public ULID des commandes et de
 * leurs lignes. Additif : clés primaires et relations inchangées ; le numéro
 * de bon de commande existant reste la référence métier des commandes.
 */
return new class extends Migration
{
    public function up(): void
    {
        IdentifiantsPublics::ajouter('commandes');
        IdentifiantsPublics::ajouter('article_commande');
    }

    public function down(): void
    {
        IdentifiantsPublics::retirer('article_commande');
        IdentifiantsPublics::retirer('commandes');
    }
};

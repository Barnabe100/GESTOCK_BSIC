<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Décision A (01/12/2026) : chaque révocation d'un remplacement temporaire
 * conserve son motif (par exemple la mise en conformité avec la règle
 * d'appartenance à la même entité), en plus de sa date et de son auteur.
 * Colonne facultative : aucune donnée existante n'est modifiée.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('interims_validation', function (Blueprint $table) {
            $table->string('motif_revocation', 255)->nullable()->after('revoque_par');
        });
    }

    public function down(): void
    {
        Schema::table('interims_validation', function (Blueprint $table) {
            $table->dropColumn('motif_revocation');
        });
    }
};

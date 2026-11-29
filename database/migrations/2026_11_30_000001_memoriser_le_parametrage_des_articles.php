<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Anomalie A : éligibilité PERSISTANTE des articles au catalogue des demandes.
 *
 * `articles.parametre_le` mémorise la date du premier paramétrage complet
 * (prix, stock initial et stock de sécurité renseignés). Une fois posée, elle
 * n'est jamais effacée : l'article reste éligible (s'il n'est pas archivé) même
 * si son stock devient nul ou si son prix est supprimé ensuite.
 *
 * Reprise : les articles ACTUELLEMENT paramétrés reçoivent la date de leur
 * dernière mise à jour (à défaut, de leur création). Un article dont le prix a
 * déjà été effacé avant cette migration ne peut pas être reconnu : aucune date
 * n'est inventée. Additif : aucune autre donnée modifiée.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('articles', function (Blueprint $table) {
            $table->timestamp('parametre_le')->nullable()->after('stock_securite');
        });

        DB::table('articles')
            ->whereNull('parametre_le')
            ->whereNotNull('prix_unitaire')
            ->whereNotNull('stock_initial')
            ->whereNotNull('stock_securite')
            ->update(['parametre_le' => DB::raw('COALESCE(updated_at, created_at, CURRENT_TIMESTAMP)')]);
    }

    public function down(): void
    {
        Schema::table('articles', function (Blueprint $table) {
            $table->dropColumn('parametre_le');
        });
    }
};

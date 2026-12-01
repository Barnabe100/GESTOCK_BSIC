<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Remplacements temporaires (décision du 01/12/2026) : un remplacement
 * désigne le VALIDATEUR TITULAIRE remplacé. Le remplaçant, de la même
 * entité, occupe sa place pendant la période ; l'affectation du titulaire
 * n'est jamais modifiée.
 *
 * Colonne facultative : les intérims antérieurs (remplaçant d'une autre
 * entité, règle Q3 § 4.3) n'ont pas de titulaire remplacé et restent tels
 * quels (historique conservé). Aucune donnée existante n'est modifiée.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('interims_validation', function (Blueprint $table) {
            $table->foreignId('remplace_id')->nullable()->after('user_id')->constrained('users');
        });
    }

    public function down(): void
    {
        Schema::table('interims_validation', function (Blueprint $table) {
            $table->dropConstrainedForeignId('remplace_id');
        });
    }
};

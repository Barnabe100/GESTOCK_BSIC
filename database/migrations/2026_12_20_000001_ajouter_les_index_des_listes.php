<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * E1-E2 (R16) : index des colonnes filtrées par les listes et les tableaux de
 * bord (demandes et commandes par archivage et statut). Ajout seul, sans
 * modification de données ; idempotente (un index déjà présent, même ajouté
 * hors migration, n'est pas recréé). Compatible installation neuve et base
 * existante.
 */
return new class extends Migration
{
    private const INDEX = [
        'demandes' => ['demandes_archiver_statut_index' => ['archiver', 'statut']],
        'commandes' => ['commandes_archiver_statut_index' => ['archiver', 'statut']],
    ];

    public function up(): void
    {
        foreach (self::INDEX as $table => $index) {
            foreach ($index as $nom => $colonnes) {
                if (Schema::hasTable($table) && ! Schema::hasIndex($table, $colonnes)) {
                    Schema::table($table, fn (Blueprint $t) => $t->index($colonnes, $nom));
                }
            }
        }
    }

    public function down(): void
    {
        foreach (self::INDEX as $table => $index) {
            foreach ($index as $nom => $colonnes) {
                if (Schema::hasTable($table) && Schema::hasIndex($table, $nom)) {
                    Schema::table($table, fn (Blueprint $t) => $t->dropIndex($nom));
                }
            }
        }
    }
};

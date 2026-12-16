<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Module Inventaire : ajustements signés et liés à leur ligne d'inventaire.
 *
 * - `sens` : « + » (surplus) ou « - » (manque), renseigné uniquement pour les
 *   ajustements d'inventaire. Les anciens AJUSTEMENT (sens NULL) ne sont ni
 *   modifiés ni réinterprétés : ils restent ignorés et signalés.
 * - `inventaire_ligne_id` UNIQUE : une ligne d'inventaire ne peut produire
 *   qu'un seul mouvement, même en cas de double validation simultanée.
 * - Index (article_id, date_mouvement, id) : ordre de la valorisation.
 *
 * Migration ADDITIVE : colonnes NULL, aucune donnée existante modifiée.
 * Créée, NON exécutée sur une base réelle.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('mouvement_stocks', function (Blueprint $table) {
            $table->char('sens', 1)->nullable()->after('type');
            $table->unsignedBigInteger('inventaire_ligne_id')->nullable()->unique()->after('reference_source');
            $table->index(['article_id', 'date_mouvement', 'id'], 'mouvement_stocks_chronologie_index');
        });
    }

    public function down(): void
    {
        // MySQL et MariaDB suppriment en silence l'index automatique de la clé
        // étrangère article_id dès qu'un autre index commence par article_id :
        // il est recréé avant la suppression de l'index chronologique.
        $autreIndex = collect(Schema::getIndexes('mouvement_stocks'))->contains(
            fn ($i) => ($i['columns'][0] ?? null) === 'article_id' && $i['name'] !== 'mouvement_stocks_chronologie_index'
        );
        if (! $autreIndex) {
            Schema::table('mouvement_stocks', function (Blueprint $table) {
                $table->index('article_id', 'mouvement_stocks_article_id_index');
            });
        }

        Schema::table('mouvement_stocks', function (Blueprint $table) {
            $table->dropIndex('mouvement_stocks_chronologie_index');
            $table->dropUnique(['inventaire_ligne_id']);
            $table->dropColumn(['sens', 'inventaire_ligne_id']);
        });
    }
};

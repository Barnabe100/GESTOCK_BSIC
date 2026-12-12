<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Décision d'audit (stock initial négatif) : journal des régularisations du
 * stock initial d'un article (ancienne et nouvelle quantité, motif, auteur).
 *
 * Migration additive : aucune donnée existante n'est modifiée ; les articles
 * à stock initial négatif restent tels quels jusqu'à leur régularisation
 * explicite (commande `php artisan gestok:stock:stocks-initiaux-negatifs`).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('regularisations_stock_initial', function (Blueprint $table) {
            $table->id();
            $table->foreignId('article_id')->nullable()->constrained('articles')->nullOnDelete();
            $table->string('article', 255);
            $table->integer('ancien_stock_initial');
            $table->integer('nouveau_stock_initial');
            $table->text('motif');
            $table->string('origine', 30);
            $table->foreignId('effectue_par')->nullable()->constrained('users')->nullOnDelete();
            $table->string('auteur', 255);
            $table->timestamp('created_at')->useCurrent();

            $table->index(['article_id', 'id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('regularisations_stock_initial');
    }
};

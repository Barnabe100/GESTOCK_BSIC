<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Décision R-03 : coût de valorisation du stock initial, distinct du prix
 * actuel de la fiche article.
 *
 * - articles.cout_stock_initial : coût unitaire du stock initial utilisé par
 *   la valorisation (CMUP) ;
 * - articles.cout_stock_initial_fige_le : date à laquelle ce coût a été figé
 *   (premier mouvement de stock, ou correction exceptionnelle) ;
 * - corrections_cout_stock_initial : journal des corrections exceptionnelles
 *   (autorisation, motif obligatoire, ancien et nouveau coût, auteur).
 *
 * Migration additive : aucune donnée existante n'est modifiée. Les articles
 * qui ont déjà des mouvements gardent un coût non renseigné (« à régulariser ») :
 * leur coût historique n'est pas connu avec certitude et n'est pas inventé
 * (commande `php artisan gestok:stock:couts-initiaux`).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('articles', function (Blueprint $table) {
            $table->decimal('cout_stock_initial', 10, 2)->nullable()->after('stock_initial');
            $table->timestamp('cout_stock_initial_fige_le')->nullable()->after('cout_stock_initial');
        });

        Schema::create('corrections_cout_stock_initial', function (Blueprint $table) {
            $table->id();
            $table->foreignId('article_id')->nullable()->constrained('articles')->nullOnDelete();
            $table->string('article', 255);
            $table->decimal('ancien_cout', 10, 2)->nullable();
            $table->timestamp('ancien_fige_le')->nullable();
            $table->decimal('nouveau_cout', 10, 2)->nullable();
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
        Schema::dropIfExists('corrections_cout_stock_initial');

        Schema::table('articles', function (Blueprint $table) {
            $table->dropColumn(['cout_stock_initial', 'cout_stock_initial_fige_le']);
        });
    }
};

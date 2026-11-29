<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Correctif final D2 : origine générique des mouvements de stock.
 *
 * Additif et non destructif : trois colonnes nullables et un index. Les
 * mouvements existants ne reçoivent une origine que si elle est ÉTABLIE sans
 * ambiguïté par leur motif historique ET par l'existence de la source :
 * - « Livraison demande N° {id} » (SORTIE) dont la demande {id} existe ;
 * - « Réception commande N° {numéro de bon} » (ENTREE) dont la commande
 *   portant ce numéro existe.
 * Tous les autres mouvements restent sans origine : aucune référence n'est
 * inventée. Les motifs existants ne sont jamais modifiés.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('mouvement_stocks', function (Blueprint $table) {
            $table->string('source_type', 30)->nullable()->after('type');
            $table->unsignedBigInteger('source_id')->nullable()->after('source_type');
            $table->string('reference_source', 100)->nullable()->after('source_id');

            $table->index(['source_type', 'source_id'], 'mouvement_stocks_source_index');
        });

        // Livraisons de demandes (ancien motif exact, demande existante).
        DB::table('mouvement_stocks')->where('type', 'SORTIE')->where('motif', 'like', 'Livraison demande N° %')
            ->whereNull('source_type')->orderBy('id')->select('id', 'motif')
            ->chunkById(500, function ($mouvements) {
                foreach ($mouvements as $m) {
                    if (! preg_match('/^Livraison demande N° (\d+)$/u', (string) $m->motif, $r)) {
                        continue;
                    }
                    $demande = DB::table('demandes')->where('id', (int) $r[1])->first(['id', 'numero']);
                    if ($demande) {
                        DB::table('mouvement_stocks')->where('id', $m->id)->update([
                            'source_type' => 'DEMANDE', 'source_id' => $demande->id, 'reference_source' => $demande->numero,
                        ]);
                    }
                }
            });

        // Réceptions de commandes (numéro de bon unique, commande existante).
        DB::table('mouvement_stocks')->where('type', 'ENTREE')->where('motif', 'like', 'Réception commande N° %')
            ->whereNull('source_type')->orderBy('id')->select('id', 'motif')
            ->chunkById(500, function ($mouvements) {
                foreach ($mouvements as $m) {
                    $numero = mb_substr((string) $m->motif, mb_strlen('Réception commande N° '));
                    $commande = DB::table('commandes')->where('numero_bon_commande', $numero)->first(['id', 'numero_bon_commande']);
                    if ($commande) {
                        DB::table('mouvement_stocks')->where('id', $m->id)->update([
                            'source_type' => 'COMMANDE', 'source_id' => $commande->id, 'reference_source' => $commande->numero_bon_commande,
                        ]);
                    }
                }
            });
    }

    public function down(): void
    {
        Schema::table('mouvement_stocks', function (Blueprint $table) {
            $table->dropIndex('mouvement_stocks_source_index');
            $table->dropColumn(['source_type', 'source_id', 'reference_source']);
        });
    }
};

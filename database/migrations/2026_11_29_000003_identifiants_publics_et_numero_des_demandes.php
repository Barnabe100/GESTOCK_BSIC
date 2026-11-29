<?php

use App\Demandes\NumerotationDemandes;
use App\Support\IdentifiantsPublics;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Lot 3, module 2 (D11, D12, D13) : demandes.
 *
 * - ULID public des demandes et de leurs lignes (clés primaires inchangées) ;
 * - numéro métier DEM-AAAA-NNNNNN, unique et stable, avec son compteur annuel
 *   (compteurs_numeros) ; les demandes existantes reçoivent un numéro selon
 *   l'année puis l'ordre de leur création. Aucune autre donnée n'est modifiée.
 */
return new class extends Migration
{
    public function up(): void
    {
        IdentifiantsPublics::ajouter('demandes');
        IdentifiantsPublics::ajouter('article_demande');

        Schema::create('compteurs_numeros', function (Blueprint $table) {
            $table->string('prefixe', 10);
            $table->unsignedSmallInteger('annee');
            $table->unsignedInteger('dernier');
            $table->timestamps();

            $table->primary(['prefixe', 'annee']);
        });

        Schema::table('demandes', function (Blueprint $table) {
            $table->string('numero', 20)->nullable()->after('ulid');
        });

        $numerotation = new NumerotationDemandes();
        DB::table('demandes')->whereNull('numero')->select('id', 'created_at', 'date')
            ->orderByRaw('COALESCE(created_at, date) IS NULL, COALESCE(created_at, date), id')
            ->get()
            ->each(function ($d) use ($numerotation) {
                $annee = (int) substr((string) ($d->created_at ?? $d->date ?? now()), 0, 4);
                DB::table('demandes')->where('id', $d->id)->update(['numero' => $numerotation->prochainNumero($annee)]);
            });

        if (in_array(DB::getDriverName(), ['mysql', 'mariadb'], true)) {
            DB::statement('ALTER TABLE `demandes` MODIFY `numero` VARCHAR(20) NOT NULL');
        }

        Schema::table('demandes', function (Blueprint $table) {
            $table->unique('numero', 'demandes_numero_unique');
        });
    }

    public function down(): void
    {
        Schema::table('demandes', function (Blueprint $table) {
            $table->dropUnique('demandes_numero_unique');
            $table->dropColumn('numero');
        });
        Schema::dropIfExists('compteurs_numeros');
        IdentifiantsPublics::retirer('article_demande');
        IdentifiantsPublics::retirer('demandes');
    }
};

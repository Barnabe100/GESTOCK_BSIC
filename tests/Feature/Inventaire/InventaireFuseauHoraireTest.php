<?php

namespace Tests\Feature\Inventaire;

use App\Models\ArticleCommande;
use App\Models\Commande;
use App\Models\Fournisseur;
use App\Models\Inventaire;
use App\Models\MouvementStock;
use App\Support\FormatDate;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

/** I-07 : fuseau opérationnel Africa/Ouagadougou et cohérence des dates du module. */
class InventaireFuseauHoraireTest extends TestCase
{
    use OutilsInventaire;
    use RefreshDatabase;

    public function test_fuseau_configure_sans_decalage_des_donnees_historiques(): void
    {
        $this->assertSame('Africa/Ouagadougou', config('app.timezone'));
        $this->assertSame('Africa/Ouagadougou', date_default_timezone_get());
        // UTC+00:00 toute l'année, sans heure d'été : aucun décalage par rapport à l'ancien réglage UTC.
        $zone = new \DateTimeZone('Africa/Ouagadougou');
        foreach (['2025-01-15 12:00:00', '2026-07-15 23:30:00', '2026-12-31 23:59:59'] as $instant) {
            $this->assertSame(0, $zone->getOffset(new \DateTime($instant, $zone)), $instant);
        }

        // Une valeur déjà enregistrée (écrite sous UTC) est relue à l'identique.
        $this->preparerInventaire();
        $a = $this->article('Agrafes', 10);
        $id = DB::table('mouvement_stocks')->insertGetId(['article_id' => $a->id, 'type' => 'ENTREE', 'quantite' => 1, 'prix_unitaire' => 10,
            'date_mouvement' => '2026-06-01', 'created_at' => '2026-06-01 23:45:10', 'updated_at' => '2026-06-01 23:45:10']);
        $m = MouvementStock::find($id);
        $this->assertSame('2026-06-01 23:45:10', $m->created_at->format('Y-m-d H:i:s'));
        $this->assertSame('01-06-2026 23:45', FormatDate::jourHeure($m->created_at));
        $this->assertSame('01-06-2026', FormatDate::jour($m->date_mouvement));
    }

    public function test_dates_du_module_suivent_le_fuseau_du_site(): void
    {
        $this->preparerInventaire();
        // Fin de soirée à Ouagadougou : la date du jour reste celle du site.
        // H3 : l'article est créé à cette date (sa création borne ses mouvements).
        $this->travelTo(Carbon::parse('2026-12-16 23:50:00', 'Africa/Ouagadougou'));
        $a = $this->article('Agrafes', 10);

        $i = $this->creer(Inventaire::TYPE_PARTIEL, [$a]);
        $this->assertSame('2026-12-16', $i->date_debut->toDateString());
        $this->demarrer($i);
        $this->compter($i, [$a->id => ['quantite' => '8', 'motif_ecart' => 'Deux unités cassées']])->assertSessionHas('success');
        $l = $this->ligne($i, $a);
        $this->assertSame('2026-12-16 23:50:00', $l->compte_le->format('Y-m-d H:i:s'));
        $this->assertSame('16-12-2026 23:50', FormatDate::jourHeure($l->compte_le));

        // Plancher : une réception datée de la veille du comptage est refusée
        // (H3 : la mise au rebut, datée du jour, ne peut plus être antidatée).
        $c = Commande::forceCreate(['numero_bon_commande' => 'BC-FUSEAU', 'date' => '2026-12-01', 'montant' => 100,
            'fournisseur_id' => Fournisseur::factory()->create()->id, 'statut' => 'Prête pour validation', 'validation' => 1, 'livraison' => 0, 'archiver' => 0]);
        $l = ArticleCommande::create(['commande_id' => $c->id, 'article_id' => $a->id, 'quantite' => 5, 'prix_unitaire' => 100, 'quantite_livree' => 0, 'quantite_restante' => 5]);
        $this->actingAs($this->gestionnaire)->from('/x')->put(route('commandes.livrer', $c), ['date_livraison' => '2026-12-15', 'quantites' => [$l->id => 1], 'jeton_reception' => (string) Str::uuid()])
            ->assertSessionHas('error');
        $this->assertStringContainsString('comptage d’inventaire du 16-12-2026', session('error'));

        // Validation le lendemain : l'ajustement est daté du jour du site.
        $this->soumettre($i)->assertSessionHas('success');
        $this->travelTo(Carbon::parse('2026-12-17 00:10:00', 'Africa/Ouagadougou'));
        $this->valider($i)->assertSessionHas('success');
        $m = MouvementStock::where('type', 'AJUSTEMENT')->sole();
        $this->assertSame('2026-12-17', (string) $m->date_mouvement);
        $this->assertSame('2026-12-17 00:10:00', $i->fresh()->valide_le->format('Y-m-d H:i:s'));

        // Période de comptage : bornes comparées à la date du jour du site.
        $this->assertFalse($i->fresh()->dansLaPeriode());
        $this->assertTrue($i->fresh()->dansLaPeriode(Carbon::parse('2026-12-16 23:59:00', 'Africa/Ouagadougou')));
    }
}

<?php

namespace Tests\Feature\Etats;

use App\Etats\EtatsStock;
use App\Etats\Valorisation;
use App\Models\Article;
use App\Models\CorrectionCoutStockInitial;
use App\Models\User;
use App\Stock\CoutStockInitial;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Décision R-03 : coût du stock initial distinct du prix actuel de la fiche,
 * figé au premier mouvement ; correction exceptionnelle autorisée, motivée et
 * journalisée ; articles antérieurs « à régulariser » sans valeur inventée.
 */
class CoutStockInitialTest extends TestCase
{
    use OutilsEtats;
    use RefreshDatabase;

    private User $superAdmin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->preparerEtats();
        $this->superAdmin = User::factory()->create(['email' => 'super@exemple.test']);
        $this->superAdmin->assignRole('SuperAdmin');
    }

    /** Fenêtre « Stock » de la liste des articles (paramétrage), comme l'écran. */
    private function parametrer(Article $a, ?float $prix, int $stockInitial)
    {
        return $this->actingAs($this->gestionnaire)->put(route('articles.update', $a->id), [
            'prix_unitaire' => $prix, 'stock_initial' => $stockInitial,
            'stock_disponible' => $a->stock_disponible, 'stock_securite' => $a->stock_securite,
        ]);
    }

    public function test_provisoire_puis_fige_au_premier_mouvement_et_prix_actuel_sans_effet_sur_l_historique(): void
    {
        $a = $this->article('Stylo', 150, 100);
        $this->assertSame(CoutStockInitial::PROVISOIRE, CoutStockInitial::statut($a));
        $this->assertSame(150.0, $a->cmp, 'Avant tout mouvement : prix actuel (provisoire).');

        $this->sortie($a, 20, '2026-02-01');
        $a->refresh();
        $this->assertSame(CoutStockInitial::FIGE, CoutStockInitial::statut($a));
        $this->assertEquals(150, $a->cout_stock_initial);
        $this->assertNotNull($a->cout_stock_initial_fige_le);

        // Le prix ACTUEL de la fiche change : la valorisation historique ne bouge pas.
        $this->parametrer($a, 300, 100)->assertRedirect();
        $a->refresh();
        $this->assertEquals(300, $a->prix_unitaire);
        $this->assertEquals(150, $a->cout_stock_initial, 'Coût figé inchangé par le paramétrage.');
        $e = new EtatsStock('2026-01-01', '2026-03-31');
        $this->assertSame(3000.0, $e->sorties()[0]['valeur'], 'Ancienne sortie jamais recalculée au prix actuel.');
        $this->assertSame([80, 150.0, 12000.0], [$e->final()[0]['quantite'], $e->final()[0]['cmp'], $e->final()[0]['valeur']]);
        $this->assertSame(150.0, $a->cmp);
    }

    public function test_modification_ordinaire_du_cout_fige_refusee(): void
    {
        $a = $this->article('Toner', 1000, 5);
        $this->entree($a, 5, 1200, '2026-01-10');
        $a->refresh();

        $this->expectException(\LogicException::class);
        $a->forceFill(['cout_stock_initial' => 1])->save();
    }

    public function test_correction_exceptionnelle_autorisee_motivee_et_journalisee(): void
    {
        $a = $this->article('Ramette', 2500, 20);
        $this->sortie($a, 5, '2026-02-01');
        $url = route('articles.cout_stock_initial.corriger', $a->id);

        // Sans la permission dédiée : refus (le gestionnaire gère le stock mais ne corrige pas un coût figé).
        $this->actingAs($this->gestionnaire)->post($url, ['cout_stock_initial' => 2000, 'motif' => 'Facture fournisseur n° 12'])->assertForbidden();
        // Motif obligatoire.
        $this->actingAs($this->superAdmin)->from(route('articles.show', $a->id))->post($url, ['cout_stock_initial' => 2000])
            ->assertSessionHasErrors('motif');
        $this->assertEquals(2500, $a->fresh()->cout_stock_initial);

        $this->actingAs($this->superAdmin)->post($url, ['cout_stock_initial' => 2000, 'motif' => 'Facture fournisseur n° 12 du 05/01/2026'])
            ->assertRedirect(route('articles.show', $a->id));
        $a->refresh();
        $this->assertEquals(2000, $a->cout_stock_initial);
        $c = CorrectionCoutStockInitial::sole();
        $this->assertSame([2500.0, 2000.0, 'ecran', $this->superAdmin->id], [(float) $c->ancien_cout, (float) $c->nouveau_cout, $c->origine, $c->effectue_par]);
        $this->assertStringContainsString('Facture fournisseur', $c->motif);
        // Valorisation recalculée avec le coût corrigé (choix explicite et tracé).
        $this->assertSame(10000.0, (new EtatsStock('2026-01-01', '2026-03-31'))->sorties()[0]['valeur']);

        // Journal en ajout seul.
        $this->expectException(\LogicException::class);
        $c->update(['motif' => 'modifié']);
    }

    public function test_article_anterieur_a_regulariser_sans_valeur_inventee_etat_et_regularisation(): void
    {
        $a = $this->article('Classeur', 800, 50);
        // Mouvement antérieur à la règle (écrit hors application) : coût historique inconnu.
        DB::table('mouvement_stocks')->insert(['article_id' => $a->id, 'type' => 'SORTIE', 'quantite' => 10,
            'motif' => 'Ancienne livraison', 'date_mouvement' => '2026-02-01', 'created_at' => now(), 'updated_at' => now()]);
        $this->assertSame(CoutStockInitial::A_REGULARISER, CoutStockInitial::statut($a->fresh()));

        // Un nouveau mouvement ne fige PAS ce coût (ce serait un coût inventé).
        $this->sortie($a, 5, '2026-03-01');
        $this->assertNull($a->fresh()->cout_stock_initial_fige_le);

        $e = new EtatsStock('2026-01-01', '2026-06-30');
        $final = $e->final()[0];
        $this->assertSame([35, null, null], [$final['quantite'], $final['cmp'], $final['valeur']]);
        $this->assertSame(['Classeur'], array_values($e->lacunes($e->final())[Valorisation::COUT_INITIAL_A_REGULARISER]));
        $texte = $this->textePdf('etats.stock_final.pdf', ['date_debut' => '2026-01-01', 'date_fin' => '2026-06-30']);
        $this->assertStringContainsString('Coût du stock initial à régulariser', $texte);
        $this->assertNull($a->fresh()->cmp, 'Fiche article : non déterminable, jamais le prix actuel.');

        // État des données concernées (lecture seule) et export CSV.
        $csv = tempnam(sys_get_temp_dir(), 'couts');
        $this->artisan('gestok:stock:couts-initiaux', ['--csv' => $csv])
            ->expectsOutputToContain('Classeur')->expectsOutputToContain('1 article(s) listé(s)')->assertSuccessful();
        $this->assertStringContainsString('Classeur', file_get_contents($csv));
        unlink($csv);

        // Régularisation : simulation sans --confirmer, refus sans permission, puis enregistrement tracé.
        $options = ['--article' => $a->id, '--cout' => 800, '--motif' => 'Inventaire initial du 01/12/2025, pièce 7'];
        $this->artisan('gestok:stock:couts-initiaux', $options + ['--par' => 'super@exemple.test'])->assertSuccessful();
        $this->assertNull($a->fresh()->cout_stock_initial_fige_le, 'Simulation : rien n’est écrit.');
        $this->artisan('gestok:stock:couts-initiaux', $options + ['--par' => $this->gestionnaire->email, '--confirmer' => true])->assertFailed();
        $this->artisan('gestok:stock:couts-initiaux', $options + ['--par' => 'super@exemple.test', '--confirmer' => true])->assertSuccessful();

        $this->assertSame('commande', CorrectionCoutStockInitial::sole()->origine);
        $final = (new EtatsStock('2026-01-01', '2026-06-30'))->final()[0];
        $this->assertSame([35, 800.0, 28000.0], [$final['quantite'], $final['cmp'], $final['valeur']]);
    }

    /**
     * H2b (C-01) : un stock initial ne peut plus être déclaré après des
     * mouvements (ancienne voie de « paramétrage tardif » de R-03, qui figeait
     * le coût au prix déclaré). Refus explicite ; correction par inventaire.
     */
    public function test_stock_initial_declare_apres_des_mouvements_est_refuse(): void
    {
        $a = $this->article('Agrafe', null, 0);
        $this->entree($a, 10, 50, '2026-01-10');
        $this->assertNull($a->fresh()->cout_stock_initial_fige_le, 'Aucun stock initial : rien à figer.');

        $this->parametrer($a->fresh(), 40, 20)->assertSessionHasErrors('stock_initial');
        $a->refresh();
        $this->assertSame([0, 0], [(int) $a->stock_initial, (int) $a->stock_disponible], 'État inchangé (projection non suivie par l’outil de test).');
        $this->assertNull($a->prix_unitaire, 'Requête refusée : rien n’est écrit.');
        $this->assertNull($a->cout_stock_initial_fige_le);
        $this->assertSame(50.0, Valorisation::cmupPresente(Valorisation::pour([$a])->cmupA($a->id, '2026-01-31')));
    }

    public function test_fiche_article_affiche_le_cout_et_le_formulaire_selon_la_permission(): void
    {
        $a = $this->article('Toner', 1000, 5);
        $this->sortie($a, 1, '2026-02-01');

        $this->actingAs($this->superAdmin)->get(route('articles.show', $a->id))->assertOk()
            ->assertSee('Coût du stock initial')->assertSee('figé le')->assertSee('Correction exceptionnelle');
        $this->actingAs($this->gestionnaire)->get(route('articles.show', $a->id))->assertOk()
            ->assertSee('Coût du stock initial')->assertDontSee('Correction exceptionnelle');
    }
}

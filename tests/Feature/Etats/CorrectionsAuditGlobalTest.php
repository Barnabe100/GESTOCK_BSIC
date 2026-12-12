<?php

namespace Tests\Feature\Etats;

use App\Etats\EtatsDemandes;
use App\Etats\EtatsStock;
use App\Etats\Valorisation;
use App\Http\Controllers\Etats\MessagesEtats;
use App\Models\Article;
use App\Models\MouvementStock;
use App\Models\RegularisationStockInitial as Journal;
use App\Models\User;
use App\Stock\CoutStockInitial;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Maatwebsite\Excel\Facades\Excel;
use Tests\TestCase;

/**
 * Corrections de l'audit global des états : stock initial négatif (interdit à
 * la saisie, sans plantage pour l'existant, régularisation tracée),
 * migrations en attente détectées, gestion d'erreur commune des exports
 * Excel, totaux du valorisé, article créé après une livraison ancienne.
 */
class CorrectionsAuditGlobalTest extends TestCase
{
    use OutilsEtats;
    use RefreshDatabase;

    private const PERIODE = ['date_debut' => '2026-01-01', 'date_fin' => '2026-12-31'];

    private User $superAdmin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->preparerEtats();
        $this->superAdmin = User::factory()->create(['email' => 'super@exemple.test']);
        $this->superAdmin->assignRole('SuperAdmin');
    }

    /** Article à stock initial négatif existant (donnée antérieure à l'interdiction). */
    private function articleNegatif(string $libelle = 'Agrafeuse', int $stock = -5): Article
    {
        $a = $this->article($libelle, 4000, 0);
        DB::table('articles')->where('id', $a->id)->update(['stock_initial' => $stock]);

        return $a->fresh();
    }

    public function test_stock_initial_negatif_existant_sans_plantage_et_signale(): void
    {
        $a = $this->articleNegatif();
        $this->entree($a, 6, 4000, '2026-03-01');
        $this->sortie($a, 2, '2026-03-10');
        $positif = $this->article('Stylo bleu', 150, 100);
        $nul = $this->article('Toner', 1000, 0);
        $this->entree($nul, 10, 1000, '2026-02-01');

        $e = new EtatsStock(self::PERIODE['date_debut'], self::PERIODE['date_fin']);
        $final = collect($e->final())->keyBy('article');
        // Positif, nul et négatif dans le même état, sans exception.
        $this->assertSame([100, 150.0, 15000.0], [$final['Stylo bleu']['quantite'], $final['Stylo bleu']['cmp'], $final['Stylo bleu']['valeur']]);
        $this->assertSame([10, 1000.0, 10000.0], [$final['Toner']['quantite'], $final['Toner']['cmp'], $final['Toner']['valeur']]);
        // Négatif : quantité inchangée (-5 + 6 - 2), CMUP issu de l'entrée, aucune valeur inventée pour le stock initial.
        $this->assertSame(-1, $final['Agrafeuse']['quantite']);
        $valorise = collect($e->valorise())->keyBy('article')['Agrafeuse'];
        $this->assertNull($valorise['stock_debut_valeur'], 'Stock initial négatif : aucune valeur attribuée.');
        $this->assertArrayHasKey(Valorisation::STOCK_INITIAL_NEGATIF, $e->lacunes($e->valorise()));
        $this->assertSame((int) DB::table('articles')->where('id', $a->id)->value('stock_initial'), -5, 'Aucune quantité modifiée automatiquement.');

        foreach (['etats.stock_final', 'etats.stocks_valorises', 'etats.stocks', 'etats.sorties_stock', 'etats.entrees_stock'] as $etat) {
            $texte = $this->textePdf("$etat.pdf", self::PERIODE);
            $this->assertStringContainsString('Agrafeuse', $texte, $etat);
            $this->feuille("$etat.excel", self::PERIODE);
        }
        $this->assertStringContainsString('Stock initial négatif à régulariser', $this->textePdf('etats.stocks_valorises.pdf', self::PERIODE));
    }

    public function test_demandes_avec_article_negatif_ou_cree_apres_la_livraison(): void
    {
        $negatif = $this->articleNegatif('Classeur', -3);
        $recent = $this->article('Gomme', 200, 10, 'Fournitures', '2026-12-01 08:00:00');
        // Livraisons anciennes, sans sortie rattachée, avant la création de « Gomme ».
        $this->demandeLivree($this->demandeur('Siège'), '2026-04-10', [[$negatif, 2, 2], [$recent, 1, 1]], false);

        $etat = EtatsDemandes::etat('agence', self::PERIODE);
        $lignes = collect($etat['groupes'][0]['categories'])->flatMap(fn ($c) => $c['lignes'])->keyBy('article');
        $this->assertNull($lignes['Gomme']['valeur']);
        $this->assertSame([Valorisation::ARTICLE_CREE_APRES], $lignes['Gomme']['causes']);
        $this->assertArrayHasKey(Valorisation::ARTICLE_CREE_APRES, $etat['lacunes']);
        $texte = $this->textePdf('etats.demandes.par_agence.pdf', self::PERIODE);
        $this->assertStringContainsString('Article créé après la date de l’opération', $texte);
        $this->feuille('etats.demandes.par_agence.excel', self::PERIODE);
    }

    public function test_saisie_negative_refusee_formulaire_serveur_et_modele(): void
    {
        $a = $this->article('Ramette', 2500, 20);
        $parametrer = fn (Article $x, $stock, $prix = 2500) => $this->actingAs($this->gestionnaire)->from(route('articles.index'))
            ->put(route('articles.update', $x->id), ['prix_unitaire' => $prix, 'stock_initial' => $stock, 'stock_disponible' => $x->stock_disponible, 'stock_securite' => 1]);

        // Formulaire : champ borné à 0.
        $this->actingAs($this->gestionnaire)->get(route('articles.index'))->assertOk()->assertSee('name="stock_initial" min="0"', false);
        // Serveur : refus d'une valeur négative.
        $parametrer($a, -3)->assertSessionHasErrors('stock_initial');
        $this->assertSame(20, (int) $a->fresh()->stock_initial);
        // Valeur positive ou nulle acceptée comme avant.
        $parametrer($a, 0)->assertSessionHasNoErrors();
        $this->assertSame(0, (int) $a->fresh()->stock_initial);

        // Article déjà négatif : ses autres champs restent modifiables (valeur inchangée)…
        $n = $this->articleNegatif();
        $parametrer($n, -5, 4500)->assertSessionHasNoErrors();
        $this->assertEquals(4500, $n->fresh()->prix_unitaire);
        // … mais sa correction passe par la régularisation tracée.
        $parametrer($n->fresh(), 2)->assertSessionHasErrors('stock_initial');
        $this->assertSame(-5, (int) $n->fresh()->stock_initial);

        // Traitements métier et imports : garde du modèle.
        $this->expectException(ValidationException::class);
        Article::factory()->create(['stock_initial' => -1]);
    }

    public function test_regularisation_tracee_ecran_et_commande_sans_valeur_inventee(): void
    {
        $a = $this->articleNegatif();
        $this->sortie($a, 1, '2026-02-01');
        $avant = MouvementStock::count();
        $url = route('articles.stock_initial.regulariser', $a->id);

        $this->actingAs($this->gestionnaire)->post($url, ['stock_initial' => 3, 'motif' => 'Inventaire du 01/01/2026'])->assertForbidden();
        $this->actingAs($this->superAdmin)->from(route('articles.show', $a->id))->post($url, ['stock_initial' => 3])->assertSessionHasErrors('motif');
        $this->actingAs($this->superAdmin)->from(route('articles.show', $a->id))->post($url, ['stock_initial' => -2, 'motif' => 'Inventaire du 01/01/2026'])
            ->assertSessionHasErrors('stock_initial');

        // État des articles concernés (lecture seule).
        $this->artisan('gestok:stock:stocks-initiaux-negatifs')->expectsOutputToContain('Agrafeuse')
            ->expectsOutputToContain('1 article(s) à stock initial négatif')->assertSuccessful();
        // Commande : simulation, refus sans permission, puis enregistrement tracé.
        $options = ['--article' => $a->id, '--stock' => 3, '--motif' => 'Inventaire du 01/01/2026, pièce 4'];
        $this->artisan('gestok:stock:stocks-initiaux-negatifs', $options + ['--par' => 'super@exemple.test'])->assertSuccessful();
        $this->assertSame(-5, (int) $a->fresh()->stock_initial, 'Simulation : rien n’est écrit.');
        $this->artisan('gestok:stock:stocks-initiaux-negatifs', $options + ['--par' => $this->gestionnaire->email, '--confirmer' => true])->assertFailed();
        $this->artisan('gestok:stock:stocks-initiaux-negatifs', $options + ['--par' => 'super@exemple.test', '--confirmer' => true])->assertSuccessful();

        $a->refresh();
        $this->assertSame(3, (int) $a->stock_initial);
        $j = Journal::sole();
        $this->assertSame([-5, 3, 'commande', $this->superAdmin->id], [(int) $j->ancien_stock_initial, (int) $j->nouveau_stock_initial, $j->origine, $j->effectue_par]);
        $this->assertSame($avant, MouvementStock::count(), 'Aucun mouvement créé.');
        // Coût non inventé : stock initial devenu positif après des mouvements, coût « à régulariser ».
        $this->assertSame(CoutStockInitial::A_REGULARISER, CoutStockInitial::statut($a));
        $this->assertNull(collect((new EtatsStock('2026-01-01', '2026-12-31'))->final())->firstWhere('article', 'Agrafeuse')['valeur']);
        // Plus rien à régulariser ; journal en ajout seul.
        $this->actingAs($this->superAdmin)->from(route('articles.show', $a->id))->post($url, ['stock_initial' => 4, 'motif' => 'Inventaire du 01/01/2026'])
            ->assertSessionHasErrors('stock_initial');
        $this->expectException(\LogicException::class);
        $j->delete();
    }

    public function test_fiche_article_signale_le_stock_initial_negatif(): void
    {
        $a = $this->articleNegatif();
        $this->actingAs($this->superAdmin)->get(route('articles.show', $a->id))->assertOk()
            ->assertSee('Négatif : -5')->assertSee('Régularisation du stock initial');
        $this->actingAs($this->gestionnaire)->get(route('articles.show', $a->id))->assertOk()
            ->assertSee('Négatif : -5')->assertDontSee('Régularisation du stock initial');
    }

    public function test_verifier_prerequis_detecte_les_migrations_en_attente(): void
    {
        $this->artisan('gestok:verifier-prerequis')->expectsOutputToContain('Migrations : toutes appliquées')->assertSuccessful();

        DB::table('migrations')->where('migration', '2026_12_13_000001_tracer_les_regularisations_du_stock_initial')->delete();
        $this->artisan('gestok:verifier-prerequis')
            ->expectsOutputToContain('2026_12_13_000001_tracer_les_regularisations_du_stock_initial')
            ->assertFailed();
    }

    public function test_exports_excel_hors_menu_erreur_journalisee_et_message_standard(): void
    {
        Excel::shouldReceive('download')->andThrow(new \RuntimeException('Panne simulée de l’export'));

        foreach (['etats.articles.stock_par_article.excel', 'etats.demandes.validees.excel', 'etats.demandes.par_service.excel'] as $route) {
            $this->actingAs($this->gestionnaire)->get(route($route))
                ->assertRedirect()->assertSessionHas('error', MessagesEtats::ERREUR_TECHNIQUE);
        }
    }

    public function test_totaux_du_valorise_sans_renvoi_a_la_ligne(): void
    {
        $this->article('Balai', null, 3);
        $html = view('etats.stocks.etat_valorise', ['data' => (new EtatsStock('2026-01-01', '2026-12-31'))->valorise(),
            'lacunes' => [], 'dateDebut' => '2026-01-01', 'dateFin' => '2026-12-31'])->render();
        $this->assertMatchesRegularExpression('/<td class="nowrap">[\d  ]+ \*<\/td>/u', $html);
    }
}

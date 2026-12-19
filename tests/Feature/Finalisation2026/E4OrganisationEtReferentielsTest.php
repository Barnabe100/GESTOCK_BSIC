<?php

namespace Tests\Feature\Finalisation2026;

use App\Models\Agence;
use App\Models\ArticleCommande;
use App\Models\ArticleDemande;
use App\Models\Categorie;
use App\Models\Commande;
use App\Models\Demande;
use App\Models\Departement;
use App\Models\Fournisseur;
use App\Models\HistoriqueReferentiel;
use App\Models\Service;
use App\Models\TypeArticle;
use App\Models\User;
use App\Support\ClesEtrangeresProtegees;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\EtatStockHistorique;
use Tests\TestCase;

/**
 * Lot J (E-03, A-22) et M-04 (A-27) : archivage contrôlé des entités
 * organisationnelles et des référentiels, plus aucune suppression physique,
 * clés organisationnelles en RESTRICT, journal des référentiels.
 */
class E4OrganisationEtReferentielsTest extends TestCase
{
    use RefreshDatabase;

    /** Motif d'archivage, désormais obligatoire pour tout référentiel. */
    private const MOTIF = ['motif_archivage' => 'Référentiel devenu sans objet'];

    private const CLES = [
        'departements_agence_id_foreign' => ['departements', 'agence_id', 'agences'],
        'services_departement_id_foreign' => ['services', 'departement_id', 'departements'],
    ];

    private User $admin;

    private User $gestionnaire;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesAndPermissionsSeeder::class);
        $this->admin = $this->compte(['SuperAdmin']);
        $this->gestionnaire = $this->compte(['Gestionnaire']);
    }

    private function compte(array $roles, array $attr = []): User
    {
        $u = User::factory()->create($attr);
        $u->assignRole($roles);

        return $u;
    }

    public function test_cles_organisationnelles_en_restrict_apres_migration(): void
    {
        $this->assertSame(['departements.agence_id' => 'RESTRICT', 'services.departement_id' => 'RESTRICT'], ClesEtrangeresProtegees::regles(self::CLES));
    }

    public function test_departement_engage_refus_motive_puis_archivage_journalise_et_reactivation(): void
    {
        $departement = Departement::factory()->create();
        $service = Service::factory()->create(['departement_id' => $departement->id]);
        $agent = User::factory()->create(['departement_id' => $departement->id, 'service_id' => $service->id]);

        $this->actingAs($this->admin)->from(route('departements.index'))->delete(route('departements.destroy', $departement->id), self::MOTIF)
            ->assertSessionHas('error', fn ($m) => str_contains($m, '1 compte(s) actif(s)') && str_contains($m, '1 service(s) actif(s)'));
        $this->assertDatabaseHas('departements', ['id' => $departement->id, 'archiver' => 0]);

        // Service engagé : refus ; agent réaffecté : archivage du service, puis du département.
        $this->actingAs($this->admin)->from(route('services.index'))->delete(route('services.destroy', $service->id), self::MOTIF)->assertSessionHas('error');
        $agent->forceFill(['departement_id' => null, 'service_id' => null])->save();
        $this->actingAs($this->admin)->delete(route('services.destroy', $service->id), self::MOTIF)->assertRedirect(route('services.index'));
        $this->actingAs($this->admin)->delete(route('departements.destroy', $departement->id), self::MOTIF)->assertRedirect(route('departements.index'));

        $this->assertDatabaseHas('departements', ['id' => $departement->id, 'archiver' => 1]);
        $this->assertDatabaseHas('services', ['id' => $service->id, 'archiver' => 1]);
        $this->assertSame(['archivage'], HistoriqueReferentiel::where('objet_type', 'departement')->where('objet_id', $departement->id)->pluck('action')->all());

        // Réactivation : le service exige un département actif.
        $this->actingAs($this->admin)->from(route('services.index'))->patch(route('services.reactiver', $service->id))
            ->assertSessionHas('error', fn ($m) => str_contains($m, 'est archivé'));
        $this->actingAs($this->admin)->get(route('departements.index'))->assertOk()->assertSee('Départements archivés')->assertSee(route('departements.reactiver', $departement->id), false);
        $this->actingAs($this->admin)->patch(route('departements.reactiver', $departement->id))->assertSessionHas('success');
        $this->actingAs($this->admin)->patch(route('services.reactiver', $service->id))->assertSessionHas('success');
        $this->assertDatabaseHas('services', ['id' => $service->id, 'archiver' => 0]);
        $this->assertSame(1, HistoriqueReferentiel::where('objet_type', 'service')->where('action', 'reactivation')->count());
    }

    public function test_aucune_cascade_une_agence_supprimee_en_sql_est_refusee(): void
    {
        $departement = Departement::factory()->create();

        $this->expectException(\Illuminate\Database\QueryException::class);
        DB::table('agences')->where('id', $departement->agence_id)->delete();
    }

    public function test_reactivation_reservee_aux_capacites_d_organisation(): void
    {
        $departement = Departement::factory()->create();
        $departement->forceFill(['archiver' => 1])->save();
        $this->actingAs($this->gestionnaire)->patch(route('departements.reactiver', $departement->id))->assertForbidden();
        $this->actingAs($this->compte(['Consultant']))->patch(route('departements.reactiver', $departement->id))->assertForbidden();
    }

    public function test_article_engage_refuse_et_stock_restant_avertit(): void
    {
        $article = EtatStockHistorique::fabrique(['stock_disponible' => 6, 'stock_initial' => 6]);
        $demande = Demande::factory()->create(['statut' => 'En attente gestionnaire', 'validation_superieur' => 1]);
        $ligne = ArticleDemande::factory()->create(['demande_id' => $demande->id, 'article_id' => $article->id, 'quantite' => 2]);

        $this->actingAs($this->gestionnaire)->from(route('articles.index'))->delete(route('articles.destroy', $article->id), self::MOTIF)
            ->assertSessionHas('error', fn ($m) => str_contains($m, '1 demande(s) en cours'));
        $this->assertSame(0, (int) $article->fresh()->archiver);

        $demande->forceFill(['statut' => 'Livrée - Demande clôturée'])->save();
        $commande = Commande::forceCreate(['numero_bon_commande' => 'BC-'.Str::random(6), 'date' => '2026-11-01', 'montant' => 100,
            'fournisseur_id' => Fournisseur::factory()->create()->id, 'statut' => 'Prête pour validation', 'validation' => 1, 'livraison' => 0, 'archiver' => 0]);
        ArticleCommande::create(['commande_id' => $commande->id, 'article_id' => $article->id, 'quantite' => 1, 'prix_unitaire' => 100, 'quantite_livree' => 0, 'quantite_restante' => 1]);
        $this->actingAs($this->gestionnaire)->from(route('articles.index'))->delete(route('articles.destroy', $article->id), self::MOTIF)
            ->assertSessionHas('error', fn ($m) => str_contains($m, '1 commande(s) ouverte(s)'));

        $commande->forceFill(['statut' => Commande::STATUT_ANNULEE])->save();
        $stock = (int) $article->fresh()->stock_disponible;
        $this->actingAs($this->gestionnaire)->delete(route('articles.destroy', $article->id), self::MOTIF)
            ->assertRedirect(route('articles.index'))->assertSessionHas('warning', fn ($m) => str_contains($m, '6 unité(s) en stock'));
        $this->assertSame(1, (int) $article->fresh()->archiver);
        $this->assertSame($stock, (int) $article->fresh()->stock_disponible, 'Archivage sans écriture de stock.');
        $this->assertSame(6, HistoriqueReferentiel::where('objet_type', 'article')->sole()->apres['stock_disponible']);
    }

    public function test_categorie_et_type_portant_des_articles_actifs_refuses(): void
    {
        $categorie = Categorie::factory()->create();
        $type = TypeArticle::factory()->create();
        $article = EtatStockHistorique::fabrique(['stock_disponible' => 0, 'categorie_id' => $categorie->id, 'type_article_id' => $type->id]);

        $this->actingAs($this->gestionnaire)->from(route('categories.index'))->delete(route('categories.destroy', $categorie->id), self::MOTIF)
            ->assertSessionHas('error', fn ($m) => str_contains($m, '1 article(s) actif(s)'));
        $this->actingAs($this->gestionnaire)->from(route('type-articles.index'))->delete(route('type-articles.destroy', $type->id), self::MOTIF)
            ->assertSessionHas('error', fn ($m) => str_contains($m, '1 article(s) actif(s)'));

        $this->actingAs($this->gestionnaire)->delete(route('articles.destroy', $article->id), self::MOTIF)->assertSessionHas('success');
        $this->actingAs($this->gestionnaire)->delete(route('categories.destroy', $categorie->id), self::MOTIF)->assertSessionHas('success');
        $this->actingAs($this->gestionnaire)->delete(route('type-articles.destroy', $type->id), self::MOTIF)->assertSessionHas('success');
        $this->assertSame(1, (int) $categorie->fresh()->archiver);
        $this->assertSame(1, (int) $type->fresh()->archiver);
        $this->assertEqualsCanonicalizing(['article', 'categorie', 'type_article'], HistoriqueReferentiel::pluck('objet_type')->all());
    }

    public function test_journal_des_referentiels_immuable(): void
    {
        $categorie = Categorie::factory()->create();
        $this->actingAs($this->gestionnaire)->delete(route('categories.destroy', $categorie->id), self::MOTIF);
        $trace = HistoriqueReferentiel::sole();

        $this->expectException(\LogicException::class);
        $trace->update(['action' => 'autre']);
    }
}

<?php

namespace Tests\Feature\LotF;

use App\Exports\CategoriesExport;
use App\Exports\ServicesExport;
use App\Models\Agence;
use App\Models\Article;
use App\Models\Categorie;
use App\Models\Departement;
use App\Models\Service;
use App\Models\User;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use PhpOffice\PhpSpreadsheet\IOFactory;
use Tests\TestCase;

/**
 * Lot F, axe 2 (décision validée) : les codes des catégories et des services
 * ne sont plus demandés, générés ni affichés nulle part ; les anciens codes
 * restent en base, inchangés ; relations et droits intacts.
 */
class LotFCodesCategoriesServicesTest extends TestCase
{
    use RefreshDatabase;

    private User $gestionnaire;

    private User $admin;

    private Departement $departement;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesAndPermissionsSeeder::class);
        $this->gestionnaire = User::factory()->create();
        $this->gestionnaire->assignRole(['Demandeur', 'Gestionnaire']);
        $this->admin = User::factory()->create();
        $this->admin->assignRole(['Admin']);
        $agence = Agence::factory()->create();
        $this->departement = Departement::factory()->create(['agence_id' => $agence->id]);
    }

    private function feuille($reponse): array
    {
        $reponse->assertOk();

        return IOFactory::load($reponse->baseResponse->getFile()->getPathname())->getActiveSheet()->toArray(null, false, false, false);
    }

    public function test_colonnes_code_facultatives_par_la_migration(): void
    {
        foreach (['categories', 'services'] as $table) {
            $colonne = collect(DB::select("SHOW COLUMNS FROM {$table} WHERE Field = 'code'"))->first();
            $this->assertSame('YES', $colonne->Null, $table);
            $this->assertTrue(Schema::hasColumn($table, 'code'), 'Colonne conservée (historique).');
            $this->assertNotEmpty(DB::select("SHOW INDEX FROM {$table} WHERE Column_name = 'code' AND Non_unique = 0"), 'Unicité conservée.');
        }
    }

    public function test_categorie_creee_et_modifiee_sans_code(): void
    {
        $this->actingAs($this->gestionnaire)->post(route('categories.store'), ['libelle' => 'Fournitures', 'description' => 'Bureau'])
            ->assertRedirect(route('categories.index'))->assertSessionHas('success');
        $c = Categorie::where('libelle', 'Fournitures')->sole();
        $this->assertNull($c->code, 'Aucun code généré.');

        // Deuxième catégorie sans code : l'unicité n'empêche pas plusieurs codes absents.
        $this->actingAs($this->gestionnaire)->post(route('categories.store'), ['libelle' => 'Entretien'])->assertSessionHas('success');
        $this->assertSame(2, Categorie::whereNull('code')->count());

        // Un code transmis par requête directe est ignoré.
        $this->actingAs($this->gestionnaire)->post(route('categories.store'), ['libelle' => 'Éclairage', 'code' => 'PIRATE'])->assertSessionHas('success');
        $this->assertNull(Categorie::where('libelle', 'Éclairage')->value('code'));

        $this->actingAs($this->gestionnaire)->put(route('categories.update', $c->id), ['libelle' => 'Fournitures de bureau', 'code' => 'X'])
            ->assertSessionHas('success');
        $this->assertSame(['Fournitures de bureau', null], [$c->fresh()->libelle, $c->fresh()->code]);
        // Le libellé reste obligatoire.
        $this->actingAs($this->gestionnaire)->from(route('categories.create'))->post(route('categories.store'), [])->assertSessionHasErrors('libelle');
    }

    public function test_service_cree_et_modifie_sans_code(): void
    {
        $this->actingAs($this->admin)->post(route('services.store'), ['nom' => 'Logistique', 'departement_id' => $this->departement->id])
            ->assertRedirect(route('services.index'))->assertSessionHas('success');
        $s = Service::where('nom', 'Logistique')->sole();
        $this->assertNull($s->code);
        $this->actingAs($this->admin)->post(route('services.store'), ['nom' => 'Courrier', 'departement_id' => $this->departement->id, 'code' => 'X'])->assertSessionHas('success');
        $this->assertSame(2, Service::whereNull('code')->count());

        $this->actingAs($this->admin)->put(route('services.update', $s->id), ['nom' => 'Logistique et achats', 'departement_id' => $this->departement->id, 'code' => 'Y'])
            ->assertSessionHas('success');
        $this->assertSame(['Logistique et achats', null], [$s->fresh()->nom, $s->fresh()->code]);
        $this->actingAs($this->admin)->from(route('services.create'))->post(route('services.store'), ['departement_id' => $this->departement->id])->assertSessionHasErrors('nom');
    }

    public function test_aucun_affichage_des_codes_dans_les_vues_et_les_exports(): void
    {
        $cat = Categorie::factory()->create(['code' => 'CODECAT-ANCIEN', 'libelle' => 'Consommables']);
        $srv = Service::factory()->create(['code' => 'CODESRV-ANCIEN', 'nom' => 'Informatique', 'departement_id' => $this->departement->id]);
        Article::factory()->create(['categorie_id' => $cat->id, 'libelle' => 'Toner']);

        foreach ([route('categories.index'), route('categories.create'), route('categories.show', $cat->id), route('categories.edit', $cat->id),
            route('articles.index'), route('articles.create')] as $url) {
            $html = $this->actingAs($this->gestionnaire)->get($url)->assertOk()->getContent();
            $this->assertStringNotContainsString('CODECAT-ANCIEN', $html, $url);
            $this->assertStringNotContainsString('name="code"', $url === route('articles.create') ? '' : $html, $url);
        }
        $this->assertStringContainsString('Consommables', $this->actingAs($this->gestionnaire)->get(route('categories.show', $cat->id))->getContent());

        foreach ([route('services.index'), route('services.create'), route('services.show', $srv->id), route('services.edit', $srv->id), route('users.index')] as $url) {
            $html = $this->actingAs($this->admin)->get($url)->assertOk()->getContent();
            $this->assertStringNotContainsString('CODESRV-ANCIEN', $html, $url);
            if (! str_contains($url, '/users')) {
                $this->assertStringNotContainsString('name="code"', $html, $url);
                $this->assertDoesNotMatchRegularExpression('#<th>\s*Code\s*</th>|<label[^>]*>\s*Code#u', $html, $url);
            }
        }

        // Exports Excel et CSV : plus de colonne « Code ».
        $this->assertSame(['Libellé', 'Description'], (new CategoriesExport())->headings());
        $this->assertSame(['Nom', 'Localisation', 'Departement'], (new ServicesExport())->headings());
        $lignes = $this->feuille($this->actingAs($this->gestionnaire)->get(route('categories.export.excel')));
        $this->assertSame(['Libellé', 'Description'], $lignes[0]);
        $this->assertStringNotContainsString('CODECAT-ANCIEN', json_encode($lignes));
        $lignes = $this->feuille($this->actingAs($this->admin)->get(route('services.export.excel')));
        $this->assertSame(['Nom', 'Localisation', 'Departement'], $lignes[0]);
        $this->assertStringNotContainsString('CODESRV-ANCIEN', json_encode($lignes, JSON_UNESCAPED_UNICODE));
        $csv = $this->actingAs($this->admin)->get(route('services.export.csv'))->assertOk();
        $this->assertStringNotContainsString('CODESRV-ANCIEN', file_get_contents($csv->baseResponse->getFile()->getPathname()));
    }

    public function test_anciens_codes_conserves_et_relations_intactes(): void
    {
        $cat = Categorie::factory()->create(['code' => 'CAT-ANCIEN']);
        $srv = Service::factory()->create(['code' => 'SRV-ANCIEN', 'departement_id' => $this->departement->id]);
        $article = Article::factory()->create(['categorie_id' => $cat->id]);
        $agent = User::factory()->create(['service_id' => $srv->id, 'departement_id' => $this->departement->id]);

        // Modifications par l'interface : le code ancien n'est ni effacé ni réécrit.
        $this->actingAs($this->gestionnaire)->put(route('categories.update', $cat->id), ['libelle' => 'Renommée'])->assertSessionHas('success');
        $this->actingAs($this->admin)->put(route('services.update', $srv->id), ['nom' => 'Renommé', 'departement_id' => $this->departement->id])->assertSessionHas('success');
        $this->assertSame('CAT-ANCIEN', $cat->fresh()->code);
        $this->assertSame('SRV-ANCIEN', $srv->fresh()->code);

        // Relations par identifiant : intactes et toujours affichées par leur nom.
        $this->assertSame($cat->id, $article->fresh()->categorie_id);
        $this->assertSame($srv->id, $agent->fresh()->service_id);
        $this->assertSame('Renommée', $article->fresh()->categorie->libelle);
        $this->assertSame('Renommé', $agent->fresh()->service->nom);
        $this->actingAs($this->gestionnaire)->get(route('categories.show', $cat->id))->assertOk()->assertSee('Renommée');
        $this->actingAs($this->admin)->get(route('services.show', $srv->id))->assertOk()->assertSee('Renommé');
    }

    public function test_droits_inchanges(): void
    {
        $demandeur = User::factory()->create();
        $demandeur->assignRole('Demandeur');
        foreach (['categories.index', 'categories.create', 'services.index', 'services.create', 'categories.export.excel', 'services.export.excel'] as $route) {
            $this->actingAs($demandeur)->get(route($route))->assertForbidden();
        }
        $this->actingAs($demandeur)->post(route('categories.store'), ['libelle' => 'X'])->assertForbidden();
        // Gestionnaire : catégories oui, services non (inchangé).
        $this->actingAs($this->gestionnaire)->get(route('services.index'))->assertForbidden();
        $this->actingAs($this->admin)->get(route('services.index'))->assertOk();
        $this->assertSame(0, Categorie::count());
    }
}

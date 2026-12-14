<?php

namespace Tests\Feature\LotG;

use App\Exports\FournisseursExport;
use App\Models\Commande;
use App\Models\Fournisseur;
use App\Models\User;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PhpOffice\PhpSpreadsheet\IOFactory;
use Tests\TestCase;

/**
 * Lot G, axe 1 (décision validée, alignée sur le lot F) : le code fournisseur
 * n'est plus demandé, généré ni affiché ; anciens codes conservés en base ;
 * relations avec les commandes intactes ; droits inchangés.
 */
class LotGCodesFournisseursTest extends TestCase
{
    use RefreshDatabase;

    private User $gestionnaire;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesAndPermissionsSeeder::class);
        $this->gestionnaire = User::factory()->create();
        $this->gestionnaire->assignRole(['Demandeur', 'Gestionnaire', 'SuperAdmin']);
    }

    public function test_colonne_code_facultative_unicite_conservee(): void
    {
        $colonne = collect(DB::select("SHOW COLUMNS FROM fournisseurs WHERE Field = 'code'"))->first();
        $this->assertSame('YES', $colonne->Null);
        $this->assertNotEmpty(DB::select("SHOW INDEX FROM fournisseurs WHERE Column_name = 'code' AND Non_unique = 0"));
    }

    public function test_creation_et_modification_sans_code(): void
    {
        $this->actingAs($this->gestionnaire)->post(route('fournisseurs.store'), ['nom' => 'Papeterie du Centre', 'telephone' => '70000000', 'email' => 'contact@exemple.test', 'adresse' => 'Ouaga'])
            ->assertRedirect(route('fournisseurs.index'))->assertSessionHas('success');
        $f = Fournisseur::where('nom', 'Papeterie du Centre')->sole();
        $this->assertNull($f->code, 'Aucun code généré.');
        $this->actingAs($this->gestionnaire)->post(route('fournisseurs.store'), ['nom' => 'Second', 'code' => 'PIRATE'])->assertSessionHas('success');
        $this->assertSame(2, Fournisseur::whereNull('code')->count(), 'Plusieurs fournisseurs sans code ; code transmis ignoré.');

        // Modification : champs du formulaire seulement ; code et archivage jamais modifiés par cette route.
        $this->actingAs($this->gestionnaire)->put(route('fournisseurs.update', $f->id), ['nom' => 'Papeterie Centrale', 'telephone' => '71111111',
            'email' => 'achat@exemple.test', 'adresse' => 'Bobo', 'code' => 'X', 'archiver' => 1])->assertSessionHas('success');
        $f->refresh();
        $this->assertSame(['Papeterie Centrale', '71111111', 'achat@exemple.test', 'Bobo', null, false], [$f->nom, $f->telephone, $f->email, $f->adresse, $f->code, (bool) $f->archiver]);
        // Nom obligatoire (comme à la création) : plus d'erreur technique.
        $this->actingAs($this->gestionnaire)->from(route('fournisseurs.edit', $f->id))->put(route('fournisseurs.update', $f->id), ['nom' => ''])->assertSessionHasErrors('nom');
        $this->actingAs($this->gestionnaire)->from(route('fournisseurs.create'))->post(route('fournisseurs.store'), [])->assertSessionHasErrors('nom');
    }

    public function test_aucun_affichage_du_code_et_anciens_codes_conserves(): void
    {
        $ancien = Fournisseur::factory()->create(['code' => 'FRN-ANCIEN-42', 'nom' => 'Ancien fournisseur']);
        $commande = Commande::forceCreate(['numero_bon_commande' => 'BC-G2', 'date' => '2026-12-01', 'montant' => 0, 'fournisseur_id' => $ancien->id,
            'statut' => 'En préparation', 'validation' => 0, 'livraison' => 0, 'archiver' => 0]);

        foreach ([route('fournisseurs.index'), route('fournisseurs.create'), route('fournisseurs.show', $ancien->id), route('fournisseurs.edit', $ancien->id),
            route('commandes.index'), route('commandes.show', $commande), route('commandes.create')] as $url) {
            $html = $this->actingAs($this->gestionnaire)->get($url)->assertOk()->getContent();
            $this->assertStringNotContainsString('FRN-ANCIEN-42', $html, $url);
            if (str_contains($url, 'fournisseurs')) {
                $this->assertStringNotContainsString('name="code"', $html, $url);
                $this->assertDoesNotMatchRegularExpression('#<th>\s*Code\s*</th>|<label[^>]*>\s*Code\s*<#u', $html, $url);
            }
        }
        $this->actingAs($this->gestionnaire)->get(route('fournisseurs.show', $ancien->id))->assertSee('Ancien fournisseur');

        // Exports Excel et CSV : pas de code.
        $this->assertSame(['Nom', 'Téléphone', 'Email'], (new FournisseursExport())->headings());
        $x = $this->actingAs($this->gestionnaire)->get(route('fournisseurs.export.excel'))->assertOk();
        $lignes = IOFactory::load($x->baseResponse->getFile()->getPathname())->getActiveSheet()->toArray();
        $this->assertSame(['Nom', 'Téléphone', 'Email'], $lignes[0]);
        $this->assertStringNotContainsString('FRN-ANCIEN-42', json_encode($lignes));
        $c = $this->actingAs($this->gestionnaire)->get(route('fournisseurs.export.csv'))->assertOk();
        $this->assertStringNotContainsString('FRN-ANCIEN-42', file_get_contents($c->baseResponse->getFile()->getPathname()));

        // Modification par l'interface : ancien code conservé ; relation intacte.
        $this->actingAs($this->gestionnaire)->put(route('fournisseurs.update', $ancien->id), ['nom' => 'Ancien renommé'])->assertSessionHas('success');
        $this->assertSame('FRN-ANCIEN-42', $ancien->fresh()->code);
        $this->assertSame('Ancien renommé', $commande->fresh()->fournisseur->nom);
    }

    public function test_droits_inchanges(): void
    {
        $demandeur = User::factory()->create();
        $demandeur->assignRole('Demandeur');
        foreach (['fournisseurs.index', 'fournisseurs.create', 'fournisseurs.export.excel'] as $route) {
            $this->actingAs($demandeur)->get(route($route))->assertForbidden();
        }
        $this->actingAs($demandeur)->post(route('fournisseurs.store'), ['nom' => 'X'])->assertForbidden();
        $this->assertSame(0, Fournisseur::count());
    }
}

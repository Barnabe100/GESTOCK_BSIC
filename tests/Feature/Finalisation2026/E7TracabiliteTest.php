<?php

namespace Tests\Feature\Finalisation2026;

use App\Audit\JournalAudit;
use App\Models\Categorie;
use App\Models\HistoriqueReferentiel;
use App\Models\User;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\EtatStockHistorique;
use Tests\TestCase;

/**
 * Lot L1 (M-05, A-28, A-29) : journal des modifications sensibles des
 * référentiels (prix, seuils, libellés) et vue d'audit unifiée, en lecture
 * seule et cloisonnée par rôle.
 */
class E7TracabiliteTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesAndPermissionsSeeder::class);
    }

    private function compte(array $roles): User
    {
        $u = User::factory()->create();
        $u->assignRole($roles);

        return $u;
    }

    public function test_prix_seuil_et_libelle_journalises_avant_apres(): void
    {
        $gestionnaire = $this->compte(['Gestionnaire']);
        $article = EtatStockHistorique::fabrique(['stock_disponible' => 0, 'stock_initial' => 0, 'prix_unitaire' => 100, 'stock_securite' => 2]);

        $this->actingAs($gestionnaire)->put(route('articles.update', $article->id), ['stock_initial' => 0, 'prix_unitaire' => 150, 'stock_securite' => 5])
            ->assertSessionHasNoErrors();
        $trace = HistoriqueReferentiel::where('objet_type', 'article')->where('action', 'modification')->sole();
        $this->assertEquals(['prix_unitaire' => '100.00', 'stock_securite' => 2], $trace->avant);
        $this->assertEquals(['prix_unitaire' => '150.00', 'stock_securite' => 5], $trace->apres);
        $this->assertSame((int) $gestionnaire->id, (int) $trace->effectue_par);

        // Aucune trace si rien ne change.
        $this->actingAs($gestionnaire)->put(route('articles.update', $article->id), ['stock_initial' => 0, 'prix_unitaire' => 150, 'stock_securite' => 5]);
        $this->assertSame(1, HistoriqueReferentiel::where('objet_type', 'article')->count());

        $categorie = Categorie::factory()->create(['libelle' => 'Papeterie']);
        $this->actingAs($gestionnaire)->put(route('categories.update', $categorie->id), ['libelle' => 'Papeterie et fournitures'])->assertSessionHasNoErrors();
        $this->assertSame(['libelle' => 'Papeterie et fournitures'], HistoriqueReferentiel::where('objet_type', 'categorie')->sole()->apres);
    }

    public function test_vue_d_audit_cloisonnee_par_role(): void
    {
        $this->assertSame(array_keys(JournalAudit::DOMAINES), JournalAudit::domainesAutorises($this->compte(['SuperAdmin'])));
        $this->assertSame(['comptes', 'organisation', 'jours_feries'], JournalAudit::domainesAutorises($this->compte(['Admin'])));
        $this->assertSame(['demandes', 'commandes', 'inventaires', 'referentiels'], JournalAudit::domainesAutorises($this->compte(['Gestionnaire'])));

        foreach ([['Consultant'], ['Demandeur'], ['ValidateurCommande'], ['ValidateurDemande']] as $roles) {
            $this->actingAs($this->compte($roles))->get(route('journal-audit.index'))->assertForbidden();
        }

        // L'Admin ne peut pas forcer un domaine hors de son périmètre.
        $this->actingAs($this->compte(['Admin']))->get(route('journal-audit.index', ['domaine' => 'demandes']))->assertSessionHasErrors('domaine');
    }

    public function test_evenements_de_plusieurs_domaines_et_menu(): void
    {
        $admin = $this->compte(['Admin']);
        $gestionnaire = $this->compte(['Gestionnaire']);
        $this->compte(['Gestionnaire']);
        $cible = $this->compte(['Demandeur']);
        $this->actingAs($admin)->from('/users')->patch(route('users.bloquer', $cible))->assertSessionHas('success');
        $categorie = Categorie::factory()->create(['libelle' => 'Mobilier']);
        $this->actingAs($gestionnaire)->delete(route('categories.destroy', $categorie->id), ['motif_archivage' => 'Catégorie fusionnée'])->assertSessionHas('success');

        $pageAdmin = $this->actingAs($admin)->get(route('journal-audit.index'))->assertOk();
        $pageAdmin->assertSee('Blocage du compte')->assertDontSee('Catégorie Mobilier');
        // Domaines de l'Admin seulement (la reprise initiale des jours fériés y figure aussi).
        $domainesVus = collect($pageAdmin->viewData('evenements')->items())->pluck('domaine')->unique()->values()->all();
        $this->assertContains('Comptes et rôles', $domainesVus);
        $this->assertEmpty(array_diff($domainesVus, ['Comptes et rôles', 'Organisation', 'Jours fériés']));

        $pageGestionnaire = $this->actingAs($gestionnaire)->get(route('journal-audit.index'))->assertOk();
        $pageGestionnaire->assertSee('Catégorie Mobilier')->assertSee('Archivage')->assertDontSee('Blocage du compte');

        $superAdmin = $this->compte(['SuperAdmin']);
        $tout = $this->actingAs($superAdmin)->get(route('journal-audit.index'))->assertOk()->viewData('evenements');
        $this->assertGreaterThanOrEqual(2, $tout->total());
        $this->actingAs($superAdmin)->get(route('dashboard'))->assertSee(route('journal-audit.index'), false);
    }
}

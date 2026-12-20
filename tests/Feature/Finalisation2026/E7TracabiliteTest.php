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

    public function test_vue_d_audit_reservee_au_role_journal_audit(): void
    {
        // Aucun accès par défaut, y compris pour les rôles administratifs.
        foreach ([['SuperAdmin'], ['Admin'], ['Gestionnaire'], ['Consultant'], ['Demandeur'], ['ValidateurCommande'], ['ValidateurDemande']] as $roles) {
            $u = $this->compte($roles);
            $this->assertSame([], JournalAudit::domainesAutorises($u), implode(',', $roles));
            $this->actingAs($u)->get(route('journal-audit.index'))->assertForbidden();
        }

        // Rôle JournalAudit : lecture de tous les domaines.
        $auditeur = $this->compte(['JournalAudit']);
        $this->assertSame(array_keys(JournalAudit::DOMAINES), JournalAudit::domainesAutorises($auditeur));
        $this->actingAs($auditeur)->get(route('journal-audit.index', ['domaine' => 'inconnu']))->assertSessionHasErrors('domaine');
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

        // L'auditeur voit les événements de tous les domaines.
        $auditeur = $this->compte(['Gestionnaire', 'JournalAudit']);
        $page = $this->actingAs($auditeur)->get(route('journal-audit.index'))->assertOk();
        $page->assertSee('Blocage du compte')->assertSee('Catégorie Mobilier')->assertSee('Archivage');
        $domainesVus = collect($page->viewData('evenements')->items())->pluck('domaine')->unique()->values()->all();
        $this->assertContains('Comptes et rôles', $domainesVus);
        $this->assertContains('Référentiels', $domainesVus);
        $this->assertGreaterThanOrEqual(2, $page->viewData('evenements')->total());

        // Menu : présent pour l'auditeur, absent pour l'Admin et le SuperAdmin sans le rôle.
        $this->actingAs($auditeur)->get(route('dashboard'))->assertSee(route('journal-audit.index'), false);
        $this->actingAs($admin)->get(route('dashboard'))->assertDontSee(route('journal-audit.index'), false);
        $this->actingAs($this->compte(['SuperAdmin']))->get(route('dashboard'))->assertDontSee(route('journal-audit.index'), false);
    }
}

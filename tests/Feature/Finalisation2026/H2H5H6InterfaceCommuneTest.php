<?php

namespace Tests\Feature\Finalisation2026;

use App\Models\User;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Interface commune : colonnes « Actions » (organiseur partagé), pied de
 * page professionnel dans la zone de travail, recherche intégrée aux listes
 * de référentiels, scripts poussés émis une seule fois.
 */
class H2H5H6InterfaceCommuneTest extends TestCase
{
    use RefreshDatabase;

    private User $superAdmin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesAndPermissionsSeeder::class);
        $this->superAdmin = User::factory()->create();
        $this->superAdmin->assignRole(['SuperAdmin', 'Gestionnaire']);
    }

    public function test_organiseur_commun_des_colonnes_actions_charge_partout(): void
    {
        $html = $this->actingAs($this->superAdmin)->get(route('users.index'))->assertOk()->getContent();
        $this->assertStringContainsString('assets/js/gestok-interface.js"></script>', $html);
        $this->assertStringContainsString('.cellule-actions {', $html);
        $this->assertStringContainsString('flex-wrap: wrap;', $html);
        // Les droits ne changent pas : le serveur décide toujours des boutons rendus.
        $this->assertStringContainsString('title="Supprimer"', $html);

        $js = file_get_contents(public_path('assets/js/gestok-interface.js'));
        foreach (["['actions', 'action']", 'cellule-actions', "'draw.dt'", "'shown.bs.tab'", 'table.offsetWidth > conteneur.clientWidth'] as $attendu) {
            $this->assertStringContainsString($attendu, $js);
        }
    }

    public function test_pied_de_page_dans_la_zone_de_travail_avec_mentions_officielles(): void
    {
        $html = $this->actingAs($this->superAdmin)->get(route('dashboard'))->assertOk()->getContent();

        $zone = strpos($html, 'id="page-content-wrapper"');
        $pied = strpos($html, '<footer class="pied-de-page"');
        $finZone = strpos($html, 'partials.public.scripts') ?: strpos($html, 'assets/js/bootstrap.bundle.min.js');
        $this->assertNotFalse($pied);
        $this->assertGreaterThan($zone, $pied, 'Le pied de page est dans la zone de travail (à droite de la barre latérale).');
        $this->assertLessThan($finZone, $pied);
        $this->assertSame(1, substr_count($html, '<footer'), 'Un seul pied de page.');

        $this->assertStringContainsString('BSIC Burkina Faso', $html);
        $this->assertStringContainsString('Banque Sahélo-Saharienne pour l’Investissement et le Commerce', $html);
        $this->assertStringContainsString('GESTOK — Gestion de Stocks', $html);
        $this->assertStringContainsString('© '.now()->year.' BSIC Burkina Faso — Tous droits réservés.', $html);
        $this->assertStringNotContainsString('Version', substr($html, $pied), 'Aucune version affichée sans version officielle configurée.');
        $this->assertDoesNotMatchRegularExpression('#(@[a-z0-9.-]+\.[a-z]{2,}|tel:|\+226)#i', substr($html, $pied, 1500), 'Aucune coordonnée inventée.');
    }

    public function test_version_affichee_seulement_si_configuree(): void
    {
        config(['gestok.version' => '2026.12']);
        $this->actingAs($this->superAdmin)->get(route('dashboard'))->assertOk()->assertSee('Version 2026.12');
    }

    public function test_style_du_gabarit_en_colonne_pour_le_pied_de_page(): void
    {
        $html = $this->actingAs($this->superAdmin)->get(route('dashboard'))->getContent();
        $this->assertStringContainsString('#page-content-wrapper {', $html);
        $this->assertStringContainsString('min-height: 100vh;', $html);
        $this->assertStringContainsString('#page-content-wrapper > .zone-contenu', $html);
        $this->assertStringContainsString('class="container-fluid zone-contenu"', $html);
    }

    public function test_recherche_integree_aux_listes_de_referentiels(): void
    {
        $pages = [
            route('articles.create') => ['categorie_id', 'type_article_id'],
            route('departements.create') => ['agence_id'],
            route('services.create') => ['departement_id'],
            route('users.create') => ['agence_id', 'departement_id', 'service_id'],
            route('commandes.create') => ['fournisseur_id'],
        ];
        foreach ($pages as $url => $champs) {
            $html = $this->actingAs($this->superAdmin)->get($url)->assertOk()->getContent();
            foreach ($champs as $champ) {
                $this->assertMatchesRegularExpression('#<select[^>]*name="'.$champ.'"[^>]*data-recherche="toujours"#s', $html, "$url : $champ");
            }
        }
        $this->assertStringContainsString("attr('data-recherche') === 'toujours'", file_get_contents(public_path('assets/js/gestok-select.js')));
    }

    public function test_scripts_pousses_emis_une_seule_fois_apres_jquery(): void
    {
        $html = $this->actingAs($this->superAdmin)->get(route('users.create'))->assertOk()->getContent();
        $this->assertSame(1, substr_count($html, 'assets/js/users.js'), 'Plus de double exécution (head et bas de page).');
        $this->assertGreaterThan(strpos($html, 'jquery-3.7.0.min.js'), strpos($html, 'assets/js/users.js'));
        $this->assertGreaterThan(strpos($html, '</head>'), strpos($html, 'assets/js/users.js'));
    }
}

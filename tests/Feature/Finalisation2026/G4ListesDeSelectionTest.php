<?php

namespace Tests\Feature\Finalisation2026;

use App\Models\Agence;
use App\Models\Commande;
use App\Models\Fournisseur;
use App\Models\User;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Symfony\Component\Finder\Finder;
use Tests\TestCase;

/**
 * Listes de sélection avec recherche : une configuration commune
 * (assets/js/gestok-select.js, Select2 déjà présent) et un style unique pour
 * tous les formulaires ; plus d'initialisation recopiée page par page ;
 * aucune nouvelle dépendance.
 */
class G4ListesDeSelectionTest extends TestCase
{
    use RefreshDatabase;

    private User $superAdmin;

    private User $gestionnaire;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesAndPermissionsSeeder::class);
        $this->superAdmin = User::factory()->create();
        $this->superAdmin->assignRole('SuperAdmin');
        $this->gestionnaire = User::factory()->create();
        $this->gestionnaire->assignRole(['Gestionnaire']);
    }

    public function test_script_commun_charge_apres_select2_sur_toutes_les_pages(): void
    {
        $html = $this->actingAs($this->gestionnaire)->get(route('dashboard'))->assertOk()->getContent();
        $select2 = strpos($html, 'assets/js/select2.min.js"></script>');
        $commun = strpos($html, 'assets/js/gestok-select.js"></script>');
        $this->assertNotFalse($select2);
        $this->assertNotFalse($commun);
        $this->assertGreaterThan($select2, $commun);
        $this->assertStringNotContainsString('assets/js/select.js', $html);
        $this->assertFileDoesNotExist(public_path('assets/js/select.js'));
    }

    public function test_configuration_commune_complete(): void
    {
        $js = file_get_contents(public_path('assets/js/gestok-select.js'));
        foreach ([
            "select.select2, select.article-select2, select[data-recherche]", // champs couverts
            "attr('data-placeholder')",                                       // texte indicatif
            'matcher: rechercher',                                            // recherche sans accents
            'Aucun résultat ne correspond à votre recherche.',                // français
            'minimumResultsForSearch',                                        // recherche selon la taille
            "closest('.modal')",                                              // fenêtres modales
            "'shown.bs.modal'",
            "'select2:open'",                                                 // clavier : focus recherche
        ] as $attendu) {
            $this->assertStringContainsString($attendu, $js);
        }
    }

    public function test_plus_aucune_initialisation_recopiee_dans_les_vues(): void
    {
        $fichiers = (new Finder)->files()->in(resource_path('views'))->name('*.blade.php')->notPath('Others');
        $avecInit = [];
        foreach ($fichiers as $f) {
            if (preg_match('/\.select2\(\s*\{/', $f->getContents())) {
                $avecInit[] = $f->getRelativePathname();
            }
        }
        $this->assertSame([], $avecInit, 'Configuration unique : gestok-select.js.');
        $this->assertStringNotContainsString(".select2({", file_get_contents(public_path('assets/js/users.js')));
    }

    public function test_style_homogene_avec_les_champs_bootstrap(): void
    {
        $html = $this->actingAs($this->gestionnaire)->get(route('dashboard'))->assertOk()->getContent();
        $this->assertStringContainsString('.select2-container--default .select2-selection--single {', $html);
        $this->assertStringContainsString('border-radius: .375rem;', $html);
        $this->assertStringContainsString('.is-invalid + .select2-container--default .select2-selection--single', $html);
        $this->assertStringContainsString('.select2-results__option--highlighted.select2-results__option--selectable', $html);
    }

    public function test_listes_comparables_marquees_avec_texte_indicatif(): void
    {
        Agence::factory()->create();
        $pages = [
            // Refonte des formulaires : libellé relié (id), texte indicatif et recherche imposée inchangés.
            [route('commandes.create'), 'name="fournisseur_id" required class="form-control select2"
                data-placeholder="Sélectionner un fournisseur..." data-recherche="toujours"'],
            [route('departements.create'), 'data-placeholder="Sélectionner une agence..."'],
            [route('services.create'), 'data-placeholder="Sélectionner un département..."'],
            [route('users.create'), 'data-placeholder="Sélectionner un service..."'],
            [route('articles.create'), 'data-placeholder="Sélectionner une catégorie..."'],
            [route('articles.create'), 'data-placeholder="Sélectionner un type d’article..."'],
            [route('mouvements.index'), 'name="article_id" class="form-select form-select-sm" data-recherche'],
        ];
        foreach ($pages as [$url, $attendu]) {
            $this->actingAs($this->superAdmin)->get($url)->assertOk()->assertSee($attendu, false);
        }

        $c = Commande::forceCreate(['numero_bon_commande' => 'BC-'.Str::random(6), 'date' => '2026-11-20', 'montant' => 100,
            'fournisseur_id' => Fournisseur::factory()->create()->id, 'statut' => 'En préparation', 'validation' => 0, 'livraison' => 0, 'archiver' => 0]);
        $html = $this->actingAs($this->gestionnaire)->get(route('commandes.edit', $c))->assertOk()->getContent();
        $this->assertMatchesRegularExpression('#<select id="fournisseur_id" name="fournisseur_id" required class="form-control select2"\s+data-placeholder="Sélectionner un fournisseur\.\.\." data-recherche="toujours">#', $html);
        // Valeur actuelle conservée et présélectionnée (aucune perte de sélection).
        $this->assertMatchesRegularExpression('#<option value="'.$c->fournisseur_id.'"\s+selected#', $html);
    }

    public function test_listes_courtes_et_tableaux_de_bord_restent_natives(): void
    {
        $html = $this->actingAs($this->superAdmin)->get(route('agences.create'))->assertOk()->getContent();
        // Liste courte et fixe (Agence / Siège) : liste native, sans recherche.
        $this->assertMatchesRegularExpression('#<select id="type" name="type" class="form-select[^"]*"[^>]*>#', $html);
        $this->assertDoesNotMatchRegularExpression('#<select id="type"[^>]*(select2|data-recherche)#', $html);
        $this->assertStringNotContainsString('data-recherche', file_get_contents(resource_path('views/tableaux-de-bord/consultant.blade.php')),
            'Tableaux de bord R-4 non modifiés.');
    }
}

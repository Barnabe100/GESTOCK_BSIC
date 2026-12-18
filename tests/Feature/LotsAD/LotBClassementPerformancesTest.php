<?php

namespace Tests\Feature\LotsAD;

use App\Demandes\JournalDemandes;
use App\Models\Agence;
use App\Models\Article;
use App\Models\Demande;
use App\Models\HistoriqueDemande;
use App\Models\User;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;
use Tests\Support\EtatStockHistorique;

/**
 * E2 et E3 : lot B (B1 ordre décroissant côté serveur, B2 écran de
 * paramétrage des articles allégé). Base gestok_test, données fictives.
 */
class LotBClassementPerformancesTest extends TestCase
{
    use RefreshDatabase;

    private Agence $agence;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesAndPermissionsSeeder::class);
        $this->agence = Agence::factory()->create();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function compte(string|array $roles, array $attr = []): User
    {
        $u = User::factory()->create(array_merge(['agence_id' => $this->agence->id], $attr));
        $u->assignRole($roles);

        return $u;
    }

    private function demande(User $u, string $creeLe, string $objet, ?string $soumiseLe = null, string $action = JournalDemandes::SOUMISSION): Demande
    {
        Carbon::setTestNow($creeLe);
        $d = Demande::factory()->create(['user_id' => $u->id, 'objet' => $objet, 'statut' => 'En attente supérieur']);
        if ($soumiseLe) {
            HistoriqueDemande::create(['demande_id' => $d->id, 'user_id' => $u->id, 'action' => $action, 'etape' => 'demandeur',
                'statut_avant' => 'En préparation', 'statut_apres' => 'En attente supérieur', 'created_at' => $soumiseLe]);
        }

        return $d;
    }

    // ---------------- B1 ----------------

    public function test_b1_ordre_derniere_soumission_puis_creation_puis_identifiant(): void
    {
        $u = $this->compte('Demandeur');
        $ancienne = $this->demande($u, '2026-01-10 08:00:00', 'Ancienne', '2026-01-10 09:00:00');
        // Créée tôt mais RE-soumise récemment : elle remonte en tête.
        $resoumise = $this->demande($u, '2026-01-05 08:00:00', 'Resoumise', '2026-01-06 09:00:00');
        HistoriqueDemande::create(['demande_id' => $resoumise->id, 'user_id' => $u->id, 'action' => JournalDemandes::NOUVELLE_SOUMISSION,
            'etape' => 'demandeur', 'statut_avant' => 'En préparation', 'statut_apres' => 'En attente supérieur', 'created_at' => '2026-03-01 10:00:00']);
        // Brouillon jamais soumis : classé selon sa création.
        $brouillon = $this->demande($u, '2026-02-01 08:00:00', 'Brouillon');
        // Même date de création que le brouillon : départage par identifiant décroissant.
        $jumelle = $this->demande($u, '2026-02-01 08:00:00', 'Jumelle');

        $ordre = Demande::whereIn('id', [$ancienne->id, $resoumise->id, $brouillon->id, $jumelle->id])
            ->orderBy('objet')->ordreChronologique()->pluck('objet')->all();
        $this->assertSame(['Resoumise', 'Jumelle', 'Brouillon', 'Ancienne'], $ordre, 'Tout tri précédent est remplacé.');

        // Même ordre dans l'écran « Mes demandes » (rendu serveur).
        $html = $this->actingAs($u)->get(route('mes.demandes'))->assertOk()->getContent();
        $positions = array_map(fn ($o) => strpos($html, $o), ['Resoumise', 'Jumelle', 'Brouillon', 'Ancienne']);
        $trie = $positions;
        sort($trie);
        $this->assertSame($trie, $positions);
    }

    public function test_b1_ordre_applique_aux_listes_du_superieur_du_gestionnaire_et_du_valideur(): void
    {
        $demandeur = $this->compte('Demandeur');
        $sup = $this->compte(['Demandeur', 'Superieur'], ['superieur' => 1]);
        $a = $this->demande($demandeur, '2026-01-01 08:00:00', 'Premiere', '2026-01-01 09:00:00');
        $b = $this->demande($demandeur, '2026-01-02 08:00:00', 'Deuxieme', '2026-01-02 09:00:00');

        $html = $this->actingAs($sup)->get(route('demandes.superieur'))->assertOk()->getContent();
        $this->assertLessThan(strpos($html, 'Premiere'), strpos($html, 'Deuxieme'));

        Demande::whereKey([$a->id, $b->id])->update(['statut' => 'En attente gestionnaire', 'validation_superieur' => 1]);
        $gest = $this->compte(['Demandeur', 'Gestionnaire']);
        $html = $this->actingAs($gest)->get(route('demandes.gestionnaire'))->assertOk()->getContent();
        $this->assertLessThan(strpos($html, 'Premiere'), strpos($html, 'Deuxieme'));

        Demande::whereKey([$a->id, $b->id])->update(['statut' => 'En attente validation finale', 'validation_gestionnaire' => 1]);
        $val = $this->compte(['Demandeur', 'ValidateurDemande']);
        $html = $this->actingAs($val)->get(route('demandes.validation.finale.index'))->assertOk()->getContent();
        $this->assertLessThan(strpos($html, 'Premiere'), strpos($html, 'Deuxieme'));
    }

    public function test_b1_datatables_conserve_l_ordre_du_serveur(): void
    {
        $html = $this->actingAs($this->compte('Demandeur'))->get(route('mes.demandes'))->getContent();
        $this->assertMatchesRegularExpression("/\\$\\('\\.datatable'\\)\\.DataTable\\(\\{\\s*order: \\[\\],/", $html);
    }

    // ---------------- B2 ----------------

    public function test_b2_une_seule_fenetre_de_rebut_et_un_seul_formulaire_de_suppression(): void
    {
        $gest = $this->compte(['Demandeur', 'Gestionnaire']);
        $articles = Article::factory()->count(30)->create();

        $html = $this->actingAs($gest)->get(route('articles.index'))->assertOk()->getContent();
        $this->assertSame(2, substr_count($html, 'class="modal fade"'), 'Fenêtres stock et rebut partagées.');
        $this->assertSame(1, substr_count($html, 'id="formSuppressionArticle"'));
        $this->assertSame(30, substr_count($html, 'btn-rebut"'));
        foreach ($articles as $a) {
            $this->assertStringContainsString('data-url="'.route('articles.rebut', $a->id).'"', $html);
            $this->assertStringContainsString('data-url="'.route('articles.destroy', $a->id).'"', $html);
        }
        // Le bouton « Valider » de la mise au rebut est bien DANS le formulaire.
        $this->assertMatchesRegularExpression('#<form id="formRebut"[^>]*>.*?<button type="submit" class="btn btn-danger">Valider</button>\s*</div>\s*</form>#s', $html);
        // Gestionnaires délégués : les lignes des autres pages du tableau restent actives.
        $this->assertStringContainsString("$(document).on('click', '.btn-rebut'", $html);
        $this->assertStringContainsString("$(document).on('click', '.btn-stock'", $html);
    }

    public function test_b2_mise_au_rebut_et_suppression_inchangees_cote_serveur(): void
    {
        $gest = $this->compte(['Demandeur', 'Gestionnaire']);
        $a = EtatStockHistorique::fabrique(['stock_disponible' => 10]);
        $this->actingAs($gest)->from(route('articles.index'))
            ->put(route('articles.rebut', $a->id), ['quantite' => 3, 'date_rebut' => '2026-03-05', 'motif' => 'Cassé'])
            ->assertSessionHas('success');
        $this->assertSame(7, (int) $a->fresh()->stock_disponible);
        $this->actingAs($gest)->from(route('articles.index'))
            ->put(route('articles.rebut', $a->id), ['quantite' => 30, 'date_rebut' => '2026-03-05', 'motif' => 'Cassé'])
            ->assertSessionHas('error', 'Stock insuffisant');
    }

    public function test_b2_volume_nombre_de_requetes_constant(): void
    {
        $gest = $this->compte(['Demandeur', 'Gestionnaire']);
        Article::factory()->count(5)->create();
        $this->actingAs($gest)->get(route('articles.index'))->assertOk(); // amorçage (caches des permissions)
        \DB::enableQueryLog();
        $this->actingAs($gest)->get(route('articles.index'))->assertOk();
        $peu = count(\DB::getQueryLog());
        Article::factory()->count(120)->create();
        \DB::flushQueryLog();
        $this->actingAs($gest)->get(route('articles.index'))->assertOk();
        $this->assertSame($peu, count(\DB::getQueryLog()), 'Aucune requête par article (pas de N+1).');
    }
}

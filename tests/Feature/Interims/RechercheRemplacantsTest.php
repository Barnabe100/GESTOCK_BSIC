<?php

namespace Tests\Feature\Interims;

use App\Models\Agence;
use App\Models\Departement;
use App\Models\InterimValidation;
use App\Models\User;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Recherche dans les listes « Entité concernée » et « Remplaçant » : les listes
 * restent celles calculées par le serveur (aucun élargissement), les contrôles
 * serveur de désignation sont inchangés, les opérations existantes aussi.
 */
class RechercheRemplacantsTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private Agence $koudougou;

    private Agence $bobo;

    private Agence $kaya;

    private Departement $informatique;

    private User $awaKoudougou;

    private User $awaBobo;

    private User $aminata;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesAndPermissionsSeeder::class);
        $siege = Agence::factory()->siege()->create(['nom' => 'AGENCE PRINCIPALE SIEGE']);
        $this->informatique = Departement::factory()->create(['nom' => 'Département Informatique', 'agence_id' => $siege->id]);
        $this->koudougou = Agence::factory()->create(['nom' => 'AGENCE KOUDOUGOU']);
        $this->bobo = Agence::factory()->create(['nom' => 'AGENCE BOBO-DIOULASSO']);
        $this->kaya = Agence::factory()->create(['nom' => 'AGENCE KAYA']);

        $this->admin = User::factory()->create(['agence_id' => $siege->id, 'departement_id' => $this->informatique->id]);
        $this->admin->assignRole('Admin');

        // Homonymes dans deux agences, et un nom proche.
        $this->awaKoudougou = $this->superieur('OUEDRAOGO', 'Awa', $this->koudougou);
        $this->awaBobo = $this->superieur('OUEDRAOGO', 'Awa', $this->bobo);
        $this->aminata = $this->superieur('OUEDRAOGO', 'Aminata', $this->kaya);
    }

    private function superieur(string $nom, string $prenom, Agence $agence, array $attr = [], array $roles = ['Demandeur', 'Superieur']): User
    {
        $u = User::factory()->create(array_merge(['name' => $nom, 'prenom' => $prenom, 'agence_id' => $agence->id,
            'departement_id' => null, 'service_id' => null, 'superieur' => 1], $attr));
        $u->assignRole($roles);

        return $u;
    }

    /** Options d'une liste du formulaire : valeur => libellé. */
    private function optionsListe(string $page, string $nom): array
    {
        preg_match('#<select name="'.$nom.'"[^>]*>(.*?)</select>#s', $page, $m);
        preg_match_all('#<option value="([^"]*)"[^>]*>(.*?)</option>#s', $m[1] ?? '', $o, PREG_SET_ORDER);

        return collect($o)->mapWithKeys(fn ($x) => [$x[1] => trim(preg_replace('/\s+/', ' ', html_entity_decode($x[2])))])->all();
    }

    private function formulaire(User $remplacant, string $entite, array $extra = []): array
    {
        return $extra + ['entite' => $entite, 'user_id' => $remplacant->id,
            'debut_le' => now()->toDateString(), 'fin_le' => now()->addDays(5)->toDateString(), 'motif' => 'Congés'];
    }

    public function test_listes_avec_recherche_et_libelles_explicites(): void
    {
        $page = $this->actingAs($this->admin)->get(route('interims.index'))->assertOk()->getContent();

        // Recherche branchée sur les deux listes, avec la bibliothèque déjà présente.
        $this->assertStringContainsString('<select name="entite" id="interim_entite"', $page);
        $this->assertStringContainsString('<select name="user_id" id="interim_remplacant"', $page);
        $this->assertStringContainsString("$('#interim_entite').select2(", $page);
        $this->assertStringContainsString("$('#interim_remplacant').select2(", $page);
        $this->assertStringContainsString('assets/js/select2.min.js', $page);
        $this->assertStringContainsString('Aucun résultat ne correspond à votre recherche.', $page);

        // Entités : libellés par nom, siège signalé.
        $entites = $this->optionsListe($page, 'entite');
        $this->assertSame('Département Informatique (siège)', $entites['departement:'.$this->informatique->id]);
        $this->assertSame('AGENCE KOUDOUGOU', $entites['agence:'.$this->koudougou->id]);

        // Remplaçants : homonymes distingués par leur entité.
        $remplacants = $this->optionsListe($page, 'user_id');
        $this->assertSame('OUEDRAOGO Awa — AGENCE KOUDOUGOU', $remplacants[$this->awaKoudougou->id]);
        $this->assertSame('OUEDRAOGO Awa — AGENCE BOBO-DIOULASSO', $remplacants[$this->awaBobo->id]);
        $this->assertSame('OUEDRAOGO Aminata — AGENCE KAYA', $remplacants[$this->aminata->id]);
    }

    public function test_aucun_elargissement_de_la_liste_des_remplacants(): void
    {
        $bloque = $this->superieur('OUEDRAOGO', 'Bloqué', $this->kaya, ['bloque' => 1]);
        $desactive = $this->superieur('OUEDRAOGO', 'Désactivé', $this->kaya, ['desactive_le' => now()]);
        $indicateurSansRole = $this->superieur('OUEDRAOGO', 'SansRole', $this->kaya, [], ['Demandeur']);
        $roleSansIndicateur = $this->superieur('OUEDRAOGO', 'SansIndicateur', $this->kaya, ['superieur' => 0]);
        $demandeur = $this->superieur('OUEDRAOGO', 'Demandeur', $this->kaya, ['superieur' => 0], ['Demandeur']);

        $page = $this->actingAs($this->admin)->get(route('interims.index'))->assertOk()->getContent();
        $ids = array_keys(array_filter($this->optionsListe($page, 'user_id'), fn ($v, $k) => $k !== '', ARRAY_FILTER_USE_BOTH));

        $this->assertEqualsCanonicalizing([$this->awaKoudougou->id, $this->awaBobo->id, $this->aminata->id], $ids);
        foreach ([$bloque, $desactive, $indicateurSansRole, $roleSansIndicateur, $demandeur] as $u) {
            $this->assertNotContains($u->id, $ids, "$u->prenom ne doit pas être proposé");
        }
    }

    public function test_selection_d_un_remplacant_autorise_puis_consultation(): void
    {
        $this->actingAs($this->admin)->post(route('interims.store'), $this->formulaire($this->awaBobo, 'agence:'.$this->koudougou->id))
            ->assertRedirect(route('interims.index'))->assertSessionHas('success', 'Remplaçant temporaire désigné.');

        $this->assertDatabaseHas('interims_validation', ['entite_type' => 'agence', 'entite_id' => $this->koudougou->id,
            'user_id' => $this->awaBobo->id, 'designe_par' => $this->admin->id, 'revoque_le' => null]);

        $this->actingAs($this->admin)->get(route('interims.index'))->assertOk()
            ->assertSeeInOrder(['AGENCE KOUDOUGOU', 'OUEDRAOGO Awa', 'Congés', 'En vigueur']);
    }

    public function test_rejet_serveur_d_un_utilisateur_non_autorise_meme_hors_liste(): void
    {
        $bloque = $this->superieur('OUEDRAOGO', 'Bloqué', $this->kaya, ['bloque' => 1]);
        $demandeur = $this->superieur('OUEDRAOGO', 'Demandeur', $this->kaya, ['superieur' => 0], ['Demandeur']);
        $entite = 'agence:'.$this->koudougou->id;

        foreach ([$bloque, $demandeur] as $u) {
            $this->actingAs($this->admin)->from(route('interims.index'))->post(route('interims.store'), $this->formulaire($u, $entite))
                ->assertRedirect(route('interims.index'))
                ->assertSessionHas('error', 'Le remplaçant doit être un validateur supérieur désigné et actif.');
        }

        // Remplaçant de la même entité : refusé.
        $this->actingAs($this->admin)->from(route('interims.index'))->post(route('interims.store'), $this->formulaire($this->awaKoudougou, $entite))
            ->assertSessionHas('error', 'Le remplaçant appartient à cette entité : désignez-le plutôt comme deuxième validateur.');

        // Valeurs forgées : compte ou entité inexistants.
        $this->actingAs($this->admin)->from(route('interims.index'))
            ->post(route('interims.store'), ['user_id' => 999999] + $this->formulaire($this->awaBobo, $entite))->assertSessionHasErrors('user_id');
        $this->actingAs($this->admin)->from(route('interims.index'))
            ->post(route('interims.store'), $this->formulaire($this->awaBobo, 'agence:999999'))->assertSessionHasErrors(['entite' => 'Entité invalide.']);

        $this->assertSame(0, InterimValidation::count());
    }

    public function test_choix_conserves_apres_un_refus(): void
    {
        $bloque = $this->superieur('OUEDRAOGO', 'Bloqué', $this->kaya, ['bloque' => 1]);
        $entite = 'agence:'.$this->koudougou->id;

        $this->actingAs($this->admin)->from(route('interims.index'))->post(route('interims.store'), $this->formulaire($this->awaBobo, $entite, ['fin_le' => now()->subDay()->toDateString()]))
            ->assertSessionHasErrors('fin_le');

        $page = $this->actingAs($this->admin)->get(route('interims.index'))->getContent();
        $this->assertMatchesRegularExpression('#<option value="'.preg_quote($entite).'" selected>#', $page);
        $this->assertMatchesRegularExpression('#<option value="'.$this->awaBobo->id.'" selected>#', $page);
        $this->assertNotNull($bloque);
    }

    public function test_revocation_et_acces_inchanges(): void
    {
        $this->actingAs($this->admin)->post(route('interims.store'), $this->formulaire($this->awaBobo, 'agence:'.$this->koudougou->id));
        $interim = InterimValidation::firstOrFail();

        $this->actingAs($this->admin)->patch(route('interims.revoquer', $interim->id))
            ->assertRedirect(route('interims.index'))->assertSessionHas('success', 'Intérim révoqué.');
        $this->assertNotNull($interim->fresh()->revoque_le);
        $this->actingAs($this->admin)->get(route('interims.index'))->assertSee('Révoqué');

        // Réservé à la gestion des comptes.
        $this->actingAs($this->awaBobo)->get(route('interims.index'))->assertForbidden();
        $this->actingAs($this->awaBobo)->post(route('interims.store'), $this->formulaire($this->awaBobo, 'agence:'.$this->koudougou->id))->assertForbidden();
    }
}

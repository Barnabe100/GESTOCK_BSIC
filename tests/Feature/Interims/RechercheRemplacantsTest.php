<?php

namespace Tests\Feature\Interims;

use App\Models\Agence;
use App\Models\Departement;
use App\Models\InterimValidation;
use App\Models\User;
use App\Services\GestionInterims;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Recherche dans les listes « Validateur remplacé » et « Remplaçant » : les
 * listes restent celles calculées par le serveur (aucun élargissement), les
 * contrôles serveur de désignation s'appliquent même hors liste, les
 * opérations existantes (révocation, accès) sont conservées.
 *
 * Mis à jour avec la décision du 01/12/2026 : le remplaçant appartient à la
 * MÊME entité que le validateur titulaire qu'il remplace (auparavant :
 * supérieur d'une autre entité, règle Q3 § 4.3).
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

    private User $membreKoudougou;

    private User $membreBobo;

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

        // Titulaires homonymes dans deux agences, et un nom proche.
        $this->awaKoudougou = $this->compte('OUEDRAOGO', 'Awa', $this->koudougou);
        $this->awaBobo = $this->compte('OUEDRAOGO', 'Awa', $this->bobo);
        $this->aminata = $this->compte('OUEDRAOGO', 'Aminata', $this->kaya);

        // Membres non titulaires (remplaçants possibles), dont un homonyme.
        $this->membreKoudougou = $this->compte('OUEDRAOGO', 'Awa', $this->koudougou, ['superieur' => 0], ['Demandeur']);
        $this->membreBobo = $this->compte('KABORE', 'Issa', $this->bobo, ['superieur' => 0], ['Demandeur']);
    }

    private function compte(string $nom, string $prenom, Agence $agence, array $attr = [], array $roles = ['Demandeur', 'Superieur']): User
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

    private function formulaire(User $remplace, User $remplacant, array $extra = []): array
    {
        return $extra + ['remplace_id' => $remplace->id, 'user_id' => $remplacant->id,
            'debut_le' => now()->toDateString(), 'fin_le' => now()->addDays(5)->toDateString(), 'motif' => 'Congés'];
    }

    public function test_listes_avec_recherche_et_libelles_explicites(): void
    {
        $page = $this->actingAs($this->admin)->get(route('interims.index'))->assertOk()->getContent();

        // Recherche branchée sur les deux listes, avec la bibliothèque déjà présente
        // et la configuration commune des listes (gestok-select.js) : recherche
        // insensible aux accents et à l'ordre des mots, textes en français.
        $this->assertStringContainsString('<select name="remplace_id" id="interim_remplace" class="form-control" data-recherche="toujours"', $page);
        $this->assertStringContainsString('<select name="user_id" id="interim_remplacant" class="form-control" data-recherche="toujours"', $page);
        $this->assertStringContainsString('assets/js/select2.min.js', $page);
        $this->assertStringContainsString('assets/js/gestok-select.js', $page);
        $script = file_get_contents(public_path('assets/js/gestok-select.js'));
        $this->assertStringContainsString('Aucun résultat ne correspond à votre recherche.', $script);
        $this->assertStringContainsString('matcher: rechercher', $script);
        $this->assertStringContainsString("normalize('NFD')", $script);

        // Titulaires : homonymes distingués par leur entité.
        $titulaires = $this->optionsListe($page, 'remplace_id');
        $this->assertSame('OUEDRAOGO Awa — AGENCE KOUDOUGOU', $titulaires[$this->awaKoudougou->id]);
        $this->assertSame('OUEDRAOGO Awa — AGENCE BOBO-DIOULASSO', $titulaires[$this->awaBobo->id]);
        $this->assertSame('OUEDRAOGO Aminata — AGENCE KAYA', $titulaires[$this->aminata->id]);

        // Remplaçants : entité affichée.
        $remplacants = $this->optionsListe($page, 'user_id');
        $this->assertSame('OUEDRAOGO Awa — AGENCE KOUDOUGOU', $remplacants[$this->membreKoudougou->id]);
        $this->assertSame('KABORE Issa — AGENCE BOBO-DIOULASSO', $remplacants[$this->membreBobo->id]);
    }

    public function test_aucun_elargissement_des_listes(): void
    {
        $bloque = $this->compte('OUEDRAOGO', 'Bloqué', $this->kaya, ['bloque' => 1, 'superieur' => 0], ['Demandeur']);
        $desactive = $this->compte('OUEDRAOGO', 'Désactivé', $this->kaya, ['desactive_le' => now(), 'superieur' => 0], ['Demandeur']);
        $indicateurSansRole = $this->compte('OUEDRAOGO', 'SansRole', $this->kaya, [], ['Demandeur']);
        $titulaireDesactive = $this->compte('OUEDRAOGO', 'TitulaireDésactivé', $this->kaya, ['desactive_le' => now()]);

        $page = $this->actingAs($this->admin)->get(route('interims.index'))->assertOk()->getContent();
        $titulaires = array_keys(array_filter($this->optionsListe($page, 'remplace_id'), fn ($v, $k) => $k !== '', ARRAY_FILTER_USE_BOTH));
        $remplacants = array_keys(array_filter($this->optionsListe($page, 'user_id'), fn ($v, $k) => $k !== '', ARRAY_FILTER_USE_BOTH));

        $this->assertEqualsCanonicalizing([$this->awaKoudougou->id, $this->awaBobo->id, $this->aminata->id], $titulaires);
        foreach ([$bloque, $desactive, $indicateurSansRole, $titulaireDesactive, $this->awaKoudougou, $this->awaBobo] as $u) {
            $this->assertNotContains($u->id, $remplacants, "$u->prenom ne doit pas être proposé comme remplaçant");
        }
    }

    public function test_selection_d_un_remplacant_autorise_puis_consultation(): void
    {
        $this->actingAs($this->admin)->post(route('interims.store'), $this->formulaire($this->awaKoudougou, $this->membreKoudougou))
            ->assertRedirect(route('interims.index'))->assertSessionHas('success', 'Remplaçant temporaire désigné.');

        $this->assertDatabaseHas('interims_validation', ['entite_type' => 'agence', 'entite_id' => $this->koudougou->id,
            'user_id' => $this->membreKoudougou->id, 'remplace_id' => $this->awaKoudougou->id, 'designe_par' => $this->admin->id, 'revoque_le' => null]);

        $this->actingAs($this->admin)->get(route('interims.index'))->assertOk()
            ->assertSeeInOrder(['AGENCE KOUDOUGOU', 'OUEDRAOGO Awa', 'OUEDRAOGO Awa', 'Congés', 'En vigueur']);
    }

    public function test_rejet_serveur_d_un_utilisateur_non_autorise_meme_hors_liste(): void
    {
        $bloque = $this->compte('OUEDRAOGO', 'Bloqué', $this->koudougou, ['bloque' => 1, 'superieur' => 0], ['Demandeur']);
        $poster = fn (array $f) => $this->actingAs($this->admin)->from(route('interims.index'))->post(route('interims.store'), $f);

        // Remplaçant d'une autre entité : refusé.
        $poster($this->formulaire($this->awaKoudougou, $this->membreBobo))->assertSessionHas('error', GestionInterims::MESSAGE_AUTRE_ENTITE);
        // Remplaçant bloqué de la même entité : refusé.
        $poster($this->formulaire($this->awaKoudougou, $bloque))->assertSessionHas('error', GestionInterims::MESSAGE_INELIGIBLE);
        // « Validateur remplacé » qui n'est pas titulaire : refusé.
        $poster($this->formulaire($this->membreKoudougou, $bloque))->assertSessionHas('error', GestionInterims::MESSAGE_TITULAIRE);

        // Valeurs forgées : comptes inexistants, même personne.
        $poster(['user_id' => 999999] + $this->formulaire($this->awaKoudougou, $this->membreKoudougou))->assertSessionHasErrors('user_id');
        $poster(['remplace_id' => 999999] + $this->formulaire($this->awaKoudougou, $this->membreKoudougou))->assertSessionHasErrors('remplace_id');
        $poster($this->formulaire($this->awaKoudougou, $this->awaKoudougou))->assertSessionHasErrors('user_id');

        $this->assertSame(0, InterimValidation::count());
    }

    public function test_choix_conserves_apres_un_refus(): void
    {
        $this->actingAs($this->admin)->from(route('interims.index'))
            ->post(route('interims.store'), $this->formulaire($this->awaKoudougou, $this->membreKoudougou, ['fin_le' => now()->subDay()->toDateString()]))
            ->assertSessionHasErrors('fin_le');

        $page = $this->actingAs($this->admin)->get(route('interims.index'))->getContent();
        $this->assertMatchesRegularExpression('#<option value="'.$this->awaKoudougou->id.'" selected>#', $page);
        $this->assertMatchesRegularExpression('#<option value="'.$this->membreKoudougou->id.'" selected>#', $page);
    }

    public function test_revocation_et_acces_inchanges(): void
    {
        $this->actingAs($this->admin)->post(route('interims.store'), $this->formulaire($this->awaKoudougou, $this->membreKoudougou));
        $interim = InterimValidation::firstOrFail();

        $this->actingAs($this->admin)->patch(route('interims.revoquer', $interim))
            ->assertRedirect(route('interims.index'))->assertSessionHas('success', 'Intérim révoqué.');
        $this->assertNotNull($interim->fresh()->revoque_le);
        $this->actingAs($this->admin)->get(route('interims.index'))->assertSee('Révoqué');

        // Réservé à la gestion des comptes.
        $this->actingAs($this->awaBobo)->get(route('interims.index'))->assertForbidden();
        $this->actingAs($this->awaBobo)->post(route('interims.store'), $this->formulaire($this->awaKoudougou, $this->membreKoudougou))->assertForbidden();
    }
}

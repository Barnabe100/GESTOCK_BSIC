<?php

namespace Tests\Feature\Finalisation2026;

use App\Models\Agence;
use App\Models\User;
use App\Organisation\RefusOrganisation;
use App\Organisation\StructureOrganisationnelle;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Type d'entité : « Agence » par défaut à la création ; « Siège » sur choix
 * explicite (un seul siège actif) ; valeur inconnue refusée, jamais
 * convertie ; entités existantes jamais modifiées.
 */
class H4TypeAgenceParDefautTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesAndPermissionsSeeder::class);
        $this->admin = User::factory()->create();
        $this->admin->assignRole('Admin');
    }

    public function test_formulaire_initialise_sur_agence_sans_selection_imposee(): void
    {
        $html = $this->actingAs($this->admin)->get(route('agences.create'))->assertOk()->getContent();
        $this->assertMatchesRegularExpression('#<option value="AGENCE" selected>Agence</option>#', $html);
        $this->assertStringContainsString('<option value="SIEGE" >Siège</option>', $html);
        $this->assertStringContainsString('« Agence » par défaut', $html);
    }

    public function test_creation_sans_type_ou_type_vide_donne_agence(): void
    {
        foreach ([[], ['type' => ''], ['type' => 'AGENCE']] as $i => $type) {
            $this->actingAs($this->admin)->post(route('agences.store'), ['code' => "A{$i}", 'nom' => "Agence {$i}"] + $type)
                ->assertRedirect(route('agences.index'))->assertSessionHas('success');
            $this->assertSame(Agence::TYPE_AGENCE, Agence::where('code', "A{$i}")->value('type'));
        }
    }

    public function test_siege_conserve_sur_choix_explicite_et_unicite_respectee(): void
    {
        $this->actingAs($this->admin)->post(route('agences.store'), ['code' => 'S1', 'nom' => 'Siège social', 'type' => 'SIEGE'])
            ->assertSessionHas('success');
        $this->assertSame(Agence::TYPE_SIEGE, Agence::where('code', 'S1')->value('type'));

        $this->actingAs($this->admin)->from(route('agences.create'))->post(route('agences.store'), ['code' => 'S2', 'nom' => 'Autre siège', 'type' => 'SIEGE'])
            ->assertSessionHas('error', StructureOrganisationnelle::MESSAGE_SIEGE_EXISTANT);
        $this->assertSame(0, Agence::where('code', 'S2')->count());
    }

    public function test_valeur_inconnue_refusee_jamais_convertie(): void
    {
        $this->actingAs($this->admin)->from(route('agences.create'))->post(route('agences.store'), ['code' => 'X1', 'nom' => 'X', 'type' => 'DIRECTION'])
            ->assertSessionHasErrors('type');
        $this->assertSame(0, Agence::where('code', 'X1')->count());
    }

    public function test_regle_commune_de_saisie_pour_formulaire_et_import(): void
    {
        $this->assertSame(Agence::TYPE_AGENCE, StructureOrganisationnelle::typeDepuisSaisie(null));
        $this->assertSame(Agence::TYPE_AGENCE, StructureOrganisationnelle::typeDepuisSaisie('   '));
        $this->assertSame(Agence::TYPE_AGENCE, StructureOrganisationnelle::typeDepuisSaisie('agence'));
        $this->assertSame(Agence::TYPE_SIEGE, StructureOrganisationnelle::typeDepuisSaisie('Siège'));
        $this->assertSame(Agence::TYPE_SIEGE, StructureOrganisationnelle::typeDepuisSaisie('SIEGE'));

        $this->expectException(RefusOrganisation::class);
        $this->expectExceptionMessage('Type d’entité inconnu « Bureau »');
        StructureOrganisationnelle::typeDepuisSaisie('Bureau');
    }

    public function test_service_sans_type_cree_une_agence(): void
    {
        $agence = app(StructureOrganisationnelle::class)->creer(['code' => 'SV1', 'nom' => 'Par service'], $this->admin);
        $this->assertSame(Agence::TYPE_AGENCE, $agence->type);
    }

    public function test_entites_existantes_inchangees(): void
    {
        $sansType = Agence::factory()->create(['type' => null]);
        $siege = Agence::factory()->create(['type' => Agence::TYPE_SIEGE]);

        $this->actingAs($this->admin)->post(route('agences.store'), ['code' => 'N1', 'nom' => 'Nouvelle']);
        $this->actingAs($this->admin)->put(route('agences.update', $sansType->id), ['code' => $sansType->code, 'nom' => 'Renommée'])
            ->assertSessionHas('success');

        $this->assertNull($sansType->fresh()->type, 'Une modification sans type ne qualifie pas l’entité.');
        $this->assertSame(Agence::TYPE_SIEGE, $siege->fresh()->type);
    }
}

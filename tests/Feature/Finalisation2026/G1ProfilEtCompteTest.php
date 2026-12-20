<?php

namespace Tests\Feature\Finalisation2026;

use App\Http\Controllers\ProfileController;
use App\Models\HistoriqueCompte;
use App\Models\User;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * « Mon profil » (prénom, nom) et « Mon compte » (mot de passe) : rubriques
 * distinctes, sans fonction redondante ; modifications persistées et
 * journalisées, messages explicites.
 */
class G1ProfilEtCompteTest extends TestCase
{
    use RefreshDatabase;

    private User $moi;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesAndPermissionsSeeder::class);
        $this->moi = User::factory()->create(['prenom' => 'Awa', 'name' => 'Diallo']);
        $this->moi->assignRole('Demandeur');
    }

    public function test_menu_separe_mon_profil_et_mon_compte(): void
    {
        $page = $this->actingAs($this->moi)->get(route('mon.profil'))->assertOk();
        $page->assertSee(route('mon.profil'), false)->assertSee(route('profile.edit'), false)
            ->assertSee('Mon compte')->assertDontSee('Mon compte et mot de passe');
    }

    public function test_prenom_et_nom_persistes_et_journalises(): void
    {
        $this->actingAs($this->moi)->patch(route('mon.profil.update'), ['prenom' => '  Aïcha ', 'name' => 'Diallo-Ba'])
            ->assertRedirect(route('mon.profil'))->assertSessionHas('success', ProfileController::MESSAGE_PROFIL_ENREGISTRE);

        $this->assertDatabaseHas('users', ['id' => $this->moi->id, 'prenom' => 'Aïcha', 'name' => 'Diallo-Ba']);
        $trace = HistoriqueCompte::where('user_id', $this->moi->id)->where('action', 'modification')->sole();
        // Mêmes clés et mêmes valeurs ; l'ordre des clés d'une colonne JSON
        // dépend du moteur (MySQL 8 le normalise, MariaDB le conserve).
        $this->assertEquals(['prenom' => 'Awa', 'name' => 'Diallo'], $trace->donnees['avant']);
        $this->assertEquals(['prenom' => 'Aïcha', 'name' => 'Diallo-Ba'], $trace->donnees['apres']);
        $this->assertSame(['name', 'prenom'], collect($trace->donnees['apres'])->keys()->sort()->values()->all());
        $this->assertSame((int) $this->moi->id, (int) $trace->effectue_par);

        $this->actingAs($this->moi)->get(route('mon.profil'))->assertOk()
            ->assertSee('value="Aïcha"', false)->assertSee(ProfileController::MESSAGE_PROFIL_ENREGISTRE);
    }

    public function test_champs_obligatoires_et_messages_d_erreur(): void
    {
        $this->actingAs($this->moi)->from(route('mon.profil'))->patch(route('mon.profil.update'), ['prenom' => '   ', 'name' => ''])
            ->assertRedirect(route('mon.profil'))->assertSessionHasErrors(['prenom', 'name']);
        $this->actingAs($this->moi)->from(route('mon.profil'))->patch(route('mon.profil.update'), ['prenom' => str_repeat('a', 256), 'name' => 'X'])
            ->assertSessionHasErrors('prenom');

        $this->assertDatabaseHas('users', ['id' => $this->moi->id, 'prenom' => 'Awa', 'name' => 'Diallo']);
        $this->assertSame(0, HistoriqueCompte::where('user_id', $this->moi->id)->count());
        $this->assertStringContainsString('prénom', session('errors')->first('prenom'), 'Message en français.');
    }

    public function test_aucune_modification_message_et_aucune_trace(): void
    {
        $this->actingAs($this->moi)->patch(route('mon.profil.update'), ['prenom' => 'Awa', 'name' => 'Diallo'])
            ->assertRedirect(route('mon.profil'))->assertSessionHas('info', ProfileController::MESSAGE_PROFIL_INCHANGE);
        $this->assertSame(0, HistoriqueCompte::count());
    }

    public function test_un_visiteur_n_accede_a_aucune_des_deux_rubriques(): void
    {
        $this->get(route('mon.profil'))->assertRedirect('/login');
        $this->get(route('profile.edit'))->assertRedirect('/login');
        $this->patch(route('mon.profil.update'), ['prenom' => 'X', 'name' => 'Y'])->assertRedirect('/login');
        $this->assertDatabaseHas('users', ['id' => $this->moi->id, 'prenom' => 'Awa']);
    }
}

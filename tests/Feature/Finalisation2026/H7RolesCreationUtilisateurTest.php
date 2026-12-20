<?php

namespace Tests\Feature\Finalisation2026;

use App\Models\HistoriqueRole;
use App\Models\User;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Rôles attribués dès la création d'un utilisateur : mêmes règles que la
 * modification et l'import (Demandeur toujours attribué, décision E11 ;
 * SuperAdmin seulement par un SuperAdmin ; Superieur par la case dédiée),
 * enregistrés dans la même transaction et tracés.
 */
class H7RolesCreationUtilisateurTest extends TestCase
{
    use RefreshDatabase;

    private const MDP = 'Nouveau#Motdp2026';

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesAndPermissionsSeeder::class);
        $this->admin = User::factory()->create();
        $this->admin->assignRole('Admin');
    }

    private function creer(User $par, array $extra = [])
    {
        return $this->actingAs($par)->from(route('users.create'))->post(route('users.store'), $extra + [
            'name' => 'KABORE', 'prenom' => 'Issa', 'email' => 'issa@ex.test', 'password' => self::MDP, 'password_confirmation' => self::MDP,
            'agence_id' => \App\Models\Agence::factory()->create()->id, // arbitrage métier : agence obligatoire
        ]);
    }

    private function rolesDe(string $email): array
    {
        return User::where('email', $email)->firstOrFail()->getRoleNames()->sort()->values()->all();
    }

    public function test_formulaire_de_creation_affiche_les_roles(): void
    {
        $html = $this->actingAs($this->admin)->get(route('users.create'))->assertOk()->getContent();

        $this->assertStringContainsString('id="roles-compte"', $html);
        foreach (['Gestionnaire', 'ValidateurCommande', 'Consultant', 'JournalAudit', 'Admin'] as $role) {
            $this->assertStringContainsString('name="roles[]" value="'.$role.'"', $html, $role);
        }
        $this->assertStringContainsString('Consultation du journal d’audit (lecture seule)', $html);
        $this->assertStringNotContainsString('value="Superieur"', $html, 'Superieur suit la case de désignation.');
        // Demandeur coché et verrouillé ; SuperAdmin réservé au SuperAdmin.
        $this->assertMatchesRegularExpression('#value="Demandeur"\s+id="role_Demandeur"\s+checked\s+disabled#', $html);
        $this->assertMatchesRegularExpression('#value="SuperAdmin"\s+id="role_SuperAdmin"\s+disabled#', $html);
    }

    public function test_creation_sans_selection_attribue_demandeur(): void
    {
        $this->creer($this->admin)->assertRedirect(route('users.index'))->assertSessionHas('success', 'Utilisateur créé avec le rôle : Demandeur');
        $this->assertSame(['Demandeur'], $this->rolesDe('issa@ex.test'));
    }

    public function test_creation_avec_un_role(): void
    {
        $this->creer($this->admin, ['roles' => ['Gestionnaire']])->assertRedirect(route('users.index'));
        $this->assertSame(['Demandeur', 'Gestionnaire'], $this->rolesDe('issa@ex.test'));

        $u = User::where('email', 'issa@ex.test')->first();
        $traces = HistoriqueRole::where('user_id', $u->id)->orderBy('role')->get();
        $this->assertSame(['Demandeur', 'Gestionnaire'], $traces->pluck('role')->all());
        $this->assertSame(['attribue'], $traces->pluck('action')->unique()->values()->all());
        $this->assertSame(['creation'], $traces->pluck('origine')->unique()->values()->all());
        $this->assertSame([(int) $this->admin->id], $traces->pluck('effectue_par')->map(fn ($v) => (int) $v)->unique()->values()->all());
    }

    public function test_creation_avec_plusieurs_roles_dont_journal_audit(): void
    {
        $this->creer($this->admin, ['roles' => ['ValidateurCommande', 'JournalAudit', 'Superieur']])
            ->assertRedirect(route('users.index'))
            ->assertSessionHas('success', fn ($m) => str_contains($m, 'Utilisateur créé avec les rôles :') && str_contains($m, 'JournalAudit'));

        $this->assertSame(['Demandeur', 'JournalAudit', 'ValidateurCommande'], $this->rolesDe('issa@ex.test'), 'Superieur ignoré (case dédiée).');
        $u = User::where('email', 'issa@ex.test')->first();
        $this->actingAs($u)->get(route('users.edit', $u))->assertRedirect(); // fiche personnelle : renvoi
        // Rôles retrouvés dans la fiche de modification (vue par l'administrateur).
        $fiche = $this->actingAs($this->admin)->get(route('users.edit', $u))->assertOk()->getContent();
        $this->assertMatchesRegularExpression('#value="JournalAudit"\s+id="role_JournalAudit"\s+checked#', $fiche);
        $this->assertMatchesRegularExpression('#value="ValidateurCommande"\s+id="role_ValidateurCommande"\s+checked#', $fiche);
    }

    public function test_superadmin_refuse_a_un_admin_et_rien_n_est_cree(): void
    {
        $this->creer($this->admin, ['roles' => ['SuperAdmin']])->assertForbidden();
        $this->assertSame(0, User::where('email', 'issa@ex.test')->count());

        $superAdmin = User::factory()->create();
        $superAdmin->assignRole('SuperAdmin');
        $this->creer($superAdmin, ['roles' => ['SuperAdmin']])->assertRedirect(route('users.index'));
        $this->assertSame(['Demandeur', 'SuperAdmin'], $this->rolesDe('issa@ex.test'));
    }

    public function test_role_inconnu_ou_non_habilite_refuse(): void
    {
        $this->creer($this->admin, ['roles' => ['RoleFantaisie']])->assertSessionHasErrors('roles.0');
        $this->assertSame(0, User::where('email', 'issa@ex.test')->count());

        $gestionnaire = User::factory()->create();
        $gestionnaire->assignRole('Gestionnaire');
        $this->creer($gestionnaire, ['roles' => ['JournalAudit']])->assertForbidden();
        $this->assertSame(0, User::where('email', 'issa@ex.test')->count());
    }
}

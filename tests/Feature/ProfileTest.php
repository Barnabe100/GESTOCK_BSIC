<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ProfileTest extends TestCase
{
    use RefreshDatabase;

    public function test_profile_page_is_displayed(): void
    {
        $user = User::factory()->create();

        $response = $this
            ->actingAs($user)
            ->get('/profile');

        $response->assertOk();
    }

    /**
     * « Mon profil » : prénom et nom modifiés et enregistrés ; une adresse
     * e-mail transmise (requête construite) est ignorée (Lot U, U-5).
     */
    public function test_profile_information_can_be_updated(): void
    {
        $user = User::factory()->create();
        $adresse = $user->email;

        $response = $this
            ->actingAs($user)
            ->patch('/mon-profil', [
                'prenom' => 'Awa',
                'name' => 'Test User',
                'email' => 'test@example.com',
            ]);

        $response
            ->assertSessionHasNoErrors()
            ->assertRedirect('/mon-profil');

        $user->refresh();

        $this->assertSame(['Awa', 'Test User'], [$user->prenom, $user->name]);
        $this->assertSame($adresse, $user->email);
        $this->assertNotNull($user->email_verified_at);
    }

    public function test_email_verification_status_is_unchanged_when_the_email_address_is_unchanged(): void
    {
        $user = User::factory()->create();

        $response = $this
            ->actingAs($user)
            ->patch('/mon-profil', [
                'prenom' => $user->prenom,
                'name' => 'Test User',
                'email' => $user->email,
            ]);

        $response
            ->assertSessionHasNoErrors()
            ->assertRedirect('/mon-profil');

        $this->assertNotNull($user->refresh()->email_verified_at);
    }

    /** L'ancienne route de modification du profil (PATCH /profile) n'existe plus. */
    public function test_l_ancienne_route_de_modification_du_profil_est_retiree(): void
    {
        $user = User::factory()->create();
        $nom = $user->name;

        $this->actingAs($user)->patch('/profile', ['name' => 'Autre'])->assertStatus(405);
        $this->assertSame($nom, $user->fresh()->name);
    }

    /**
     * L1-3 : un utilisateur ne peut plus supprimer son propre compte, même
     * avec le bon mot de passe (remplace le test Breeze d'origine, qui
     * vérifiait que la suppression fonctionnait).
     */
    public function test_user_cannot_delete_their_own_account(): void
    {
        $user = User::factory()->create();

        $response = $this
            ->actingAs($user)
            ->from('/profile')
            ->delete('/profile', [
                'password' => 'password',
            ]);

        $response
            ->assertSessionHasErrorsIn('userDeletion', [
                'password' => "La suppression de compte n'est pas autorisée. Contactez l'administrateur.",
            ])
            ->assertRedirect('/profile');

        $this->assertAuthenticatedAs($user);
        $this->assertNotNull($user->fresh());
    }

    public function test_correct_password_must_be_provided_to_delete_account(): void
    {
        $user = User::factory()->create();

        $response = $this
            ->actingAs($user)
            ->from('/profile')
            ->delete('/profile', [
                'password' => 'wrong-password',
            ]);

        $response
            ->assertSessionHasErrorsIn('userDeletion', 'password')
            ->assertRedirect('/profile');

        $this->assertNotNull($user->fresh());
    }
}

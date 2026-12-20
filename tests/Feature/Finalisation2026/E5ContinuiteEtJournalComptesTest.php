<?php

namespace Tests\Feature\Finalisation2026;

use App\Models\ArticleDemande;
use App\Models\Commande;
use App\Models\Demande;
use App\Models\Fournisseur;
use App\Models\HistoriqueCompte;
use App\Models\User;
use App\Organisation\ContinuiteOperations;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\Feature\Inventaire\OutilsInventaire;
use Tests\TestCase;

/**
 * Lot K (E-04, A-24, A-25) : continuité des opérations ; lot L1 (C6) :
 * journal des opérations sensibles sur les comptes.
 */
class E5ContinuiteEtJournalComptesTest extends TestCase
{
    use OutilsInventaire;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->preparerInventaire();
    }

    private function codes(): array
    {
        return array_column(app(ContinuiteOperations::class)->alertes(), 'code');
    }

    public function test_titulaire_unique_et_role_sans_titulaire(): void
    {
        $alertes = app(ContinuiteOperations::class)->alertes();
        $this->assertContains(['niveau' => 'critique', 'code' => 'role_sans_titulaire', 'message' => 'Aucun titulaire actif du rôle ValidateurDemande.'], $alertes);
        $this->assertTrue(collect($alertes)->contains(fn ($a) => $a['code'] === 'titulaire_unique' && str_contains($a['message'], 'rôle Gestionnaire')));

        // Un compte bloqué ou désactivé n'est pas un titulaire actif.
        $second = $this->compte(['Gestionnaire']);
        $this->assertCount(2, app(ContinuiteOperations::class)->titulairesActifs('Gestionnaire'));
        $second->forceFill(['bloque' => true])->save();
        $this->assertCount(1, app(ContinuiteOperations::class)->titulairesActifs('Gestionnaire'));
    }

    public function test_dossiers_bloques_demande_commande_et_inventaire_sans_validateur_distinct(): void
    {
        $demande = Demande::factory()->create(['user_id' => $this->gestionnaire->id, 'statut' => 'En attente gestionnaire', 'validation_superieur' => 1]);
        ArticleDemande::factory()->create(['demande_id' => $demande->id, 'article_id' => $this->article('Ramette', 5)->id, 'quantite' => 1]);
        $validateurCommande = $this->compte(['ValidateurCommande']);
        Commande::forceCreate(['numero_bon_commande' => 'BC-'.Str::random(5), 'date' => '2026-11-01', 'montant' => 10, 'fournisseur_id' => Fournisseur::factory()->create()->id,
            'statut' => 'Prête pour validation', 'validation' => 0, 'livraison' => 0, 'archiver' => 0, 'soumise_par' => $validateurCommande->id]);

        $codes = $this->codes();
        $this->assertContains('demande_bloquee', $codes);
        $this->assertContains('commande_bloquee', $codes);

        // Inventaire soumis par le ControleurStock ; le seul ValidateurInventaire est désactivé.
        $a = $this->article('Stylo', 10);
        $i = $this->creer(\App\Models\Inventaire::TYPE_PARTIEL, [$a]);
        $this->demarrer($i);
        $this->compter($i, [$a->id => 10]);
        $this->soumettre($i)->assertSessionHas('success');
        $this->assertNotContains('inventaire_sans_validateur', $this->codes());
        $this->validateur->forceFill(['desactive_le' => now()])->save();
        $this->assertContains('inventaire_sans_validateur', $this->codes());
    }

    public function test_garde_du_dernier_titulaire_desactivation_blocage_et_retrait_de_role(): void
    {
        $admin = $this->compte(['Admin']);
        $cible = $this->gestionnaire;
        // Arbitrage métier : un compte rattaché a une agence.
        $cible->forceFill(['agence_id' => \App\Models\Agence::factory()->create()->id])->save();

        $this->actingAs($admin)->from('/users')->patch(route('users.bloquer', $cible))
            ->assertSessionHas('error', fn ($m) => str_contains($m, 'dernier titulaire actif du rôle Gestionnaire'));
        $this->assertFalse((bool) $cible->fresh()->bloque);
        $this->actingAs($admin)->from('/users')->delete(route('users.destroy', $cible))->assertSessionHas('error');
        $this->assertNull($cible->fresh()->desactive_le);
        $this->actingAs($admin)->from('/x')->put(route('users.update', $cible), ['name' => $cible->name, 'prenom' => $cible->prenom, 'email' => $cible->email,
            'agence_id' => $cible->agence_id, 'departement_id' => $cible->departement_id, 'service_id' => $cible->service_id, 'roles' => ['Demandeur'], 'habilitations_envoyees' => 1])
            ->assertSessionHas('error');
        $this->assertTrue($cible->fresh()->hasRole('Gestionnaire'));

        // Avec un second titulaire actif, le blocage est permis.
        $this->compte(['Gestionnaire']);
        $this->actingAs($admin)->from('/users')->patch(route('users.bloquer', $cible))->assertSessionHas('success');
        $this->assertTrue((bool) $cible->fresh()->bloque);
    }

    public function test_page_et_commande_de_continuite(): void
    {
        $this->actingAs($this->compte(['Admin']))->get(route('continuite.index'))->assertOk()
            ->assertSee('Continuité des opérations')->assertSee('data-alerte="role_sans_titulaire"', false);
        $this->actingAs($this->gestionnaire)->get(route('continuite.index'))->assertForbidden();
        $this->actingAs($this->consultant)->get(route('continuite.index'))->assertForbidden();
        $this->artisan('gestok:continuite')->expectsOutputToContain('[CRITIQUE] Aucun titulaire actif du rôle ValidateurDemande.')->assertExitCode(1)->run();
    }

    public function test_journal_des_comptes_c6(): void
    {
        $admin = $this->compte(['Admin']);
        $this->compte(['Gestionnaire']);
        $cible = $this->gestionnaire;
        // Arbitrage métier : un compte rattaché a une agence.
        $cible->forceFill(['agence_id' => \App\Models\Agence::factory()->create()->id])->save();

        $this->actingAs($admin)->from('/users')->patch(route('users.bloquer', $cible));
        $this->actingAs($admin)->from('/users')->patch(route('users.debloquer', $cible));
        $this->actingAs($admin)->from('/x')->put(route('users.update', $cible), ['name' => 'Nouveau nom', 'prenom' => $cible->prenom, 'email' => $cible->email,
            'agence_id' => $cible->agence_id, 'departement_id' => $cible->departement_id, 'service_id' => $cible->service_id,
            'changer_mot_de_passe' => 1, 'password' => 'Provisoire#2026', 'password_confirmation' => 'Provisoire#2026']);

        $journal = HistoriqueCompte::where('user_id', $cible->id)->orderBy('id')->get();
        $this->assertSame(['blocage', 'deblocage', 'modification', 'reinitialisation_mot_de_passe'], $journal->pluck('action')->all());
        $this->assertTrue($journal->every(fn ($l) => (int) $l->effectue_par === (int) $admin->id));
        $modification = $journal->firstWhere('action', 'modification');
        $this->assertSame(['name' => 'Nouveau nom'], $modification->donnees['apres']);
        $this->assertStringNotContainsString('Provisoire#2026', json_encode($journal->toArray()));

        // Un compte journalisé porte désormais un historique : désactivé, jamais supprimé.
        $this->assertTrue(\App\Policies\UserPolicy::porteUnHistorique($cible->fresh()));
    }
}

<?php

namespace Tests\Feature\Sauvegardes;

use App\Models\HistoriqueSauvegarde;
use App\Models\RestaurationDemande;
use App\Models\Sauvegarde;
use App\Models\SauvegardeParametres;
use App\Models\SauvegardePolitique;
use App\Models\SauvegardeVerification;
use App\Models\User;
use App\Sauvegardes\StockageSauvegardes;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use Tests\Support\EnvironnementSauvegarde;
use Tests\TestCase;

/**
 * Interface du module de sauvegarde : accès par rôles dédiés (aucun accès
 * implicite, SuperAdmin compris), mise en file des opérations, séparation
 * demandeur / approbateur, traçabilité.
 */
class InterfaceSauvegardeTest extends TestCase
{
    use EnvironnementSauvegarde;
    use RefreshDatabase;

    private User $exploitant;

    private User $approbateur;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesAndPermissionsSeeder::class);
        $this->exploitant = $this->compte(['Demandeur', 'ExploitantSauvegarde']);
        $this->approbateur = $this->compte(['Demandeur', 'ApprobateurRestauration']);
        $this->preparerSauvegarde(false);
    }

    private function compte(array $roles): User
    {
        $u = User::factory()->create();
        $u->assignRole($roles);

        return $u;
    }

    private function fictive(array $attr = []): Sauvegarde
    {
        $s = Sauvegarde::create(array_merge(['type' => Sauvegarde::MANUELLE, 'statut' => Sauvegarde::VERIFIEE, 'taille' => 10,
            'demarree_le' => now()->subHour(), 'terminee_le' => now()->subHour()], $attr));
        $stockage = new StockageSauvegardes();
        file_put_contents($stockage->cheminArchive($s->ulid), 'x');
        file_put_contents($stockage->cheminManifeste($s->ulid), '{}');

        return $s;
    }

    public function test_aucun_acces_implicite_superadmin_admin_consultant_audit(): void
    {
        foreach (['SuperAdmin', 'Admin', 'Consultant', 'JournalAudit', 'Gestionnaire'] as $role) {
            $u = $this->compte(['Demandeur', $role]);
            $this->actingAs($u)->get(route('sauvegardes.tableau-de-bord'))->assertForbidden();
            $this->actingAs($u)->post(route('sauvegardes.store'), ['motif' => 'x'])->assertForbidden();
            $this->actingAs($u)->get(route('dashboard'))->assertDontSee(route('sauvegardes.tableau-de-bord'), false);
        }
        $this->assertSame(0, Sauvegarde::count());
    }

    public function test_permission_seule_sans_role_ne_suffit_pas(): void
    {
        $u = $this->compte(['Demandeur']);
        $u->givePermissionTo(['acces-sauvegardes', 'exploitation-sauvegardes']);

        $this->actingAs($u)->get(route('sauvegardes.tableau-de-bord'))->assertForbidden();
    }

    public function test_pages_accessibles_a_l_exploitant(): void
    {
        $s = $this->fictive(['motif' => 'Avant mise à jour']);
        $p = SauvegardePolitique::create(['nom' => 'Nuit', 'active' => true, 'frequence' => 'quotidienne', 'heure' => '02:00',
            'conserver_quotidiennes' => 7, 'conserver_hebdomadaires' => 4, 'conserver_mensuelles' => 12]);
        $d = RestaurationDemande::create(['sauvegarde_id' => $s->id, 'base_cible' => 'gestok_restauration_essai', 'motif' => 'Contrôle',
            'statut' => RestaurationDemande::EN_ATTENTE, 'demandeur_id' => $this->exploitant->id]);

        $this->actingAs($this->exploitant)->get(route('sauvegardes.tableau-de-bord'))->assertOk()
            ->assertSee('Sauvegardes et restaurations')->assertSee('pas contre la perte du disque', false)->assertSee('Planificateur inactif');
        $this->actingAs($this->exploitant)->get(route('sauvegardes.historique'))->assertOk()->assertSee('Avant mise à jour');
        $this->actingAs($this->exploitant)->get(route('sauvegardes.historique', ['statut' => 'verifiee']))->assertOk();
        $this->actingAs($this->exploitant)->get(route('sauvegardes.show', $s))->assertOk()->assertSee($s->ulid);
        $this->actingAs($this->exploitant)->get(route('sauvegardes.journal'))->assertOk();
        $this->actingAs($this->exploitant)->get(route('sauvegardes.politiques.index'))->assertOk()->assertSee('Nuit');
        $this->actingAs($this->exploitant)->get(route('sauvegardes.politiques.create'))->assertOk();
        $this->actingAs($this->exploitant)->get(route('sauvegardes.politiques.edit', $p))->assertOk();
        $this->actingAs($this->exploitant)->get(route('sauvegardes.restaurations.index'))->assertOk()->assertSee('gestok_restauration_essai');
        $this->actingAs($this->exploitant)->get(route('sauvegardes.restaurations.create', ['sauvegarde' => $s->ulid]))->assertOk();
        $this->actingAs($this->exploitant)->get(route('sauvegardes.restaurations.show', $d))->assertOk()->assertDontSee('Approuver');
        $this->actingAs($this->exploitant)->get(route('dashboard'))->assertSee(route('sauvegardes.tableau-de-bord'), false);
    }

    public function test_approbateur_consulte_et_decide_sans_exploiter(): void
    {
        $s = $this->fictive();
        $this->actingAs($this->approbateur)->get(route('sauvegardes.tableau-de-bord'))->assertOk();
        $this->actingAs($this->approbateur)->post(route('sauvegardes.store'), ['motif' => 'x'])->assertForbidden();
        $this->actingAs($this->approbateur)->get(route('sauvegardes.politiques.create'))->assertForbidden();
        $this->actingAs($this->approbateur)->put(route('sauvegardes.parametres.update'), [])->assertForbidden();
        $this->actingAs($this->approbateur)->post(route('sauvegardes.verifier', $s), ['niveau' => 'standard'])->assertForbidden();
        $this->actingAs($this->approbateur)->delete(route('sauvegardes.destroy', $s), ['motif' => 'x'])->assertForbidden();
        $this->actingAs($this->approbateur)->post(route('sauvegardes.restaurations.store'), [])->assertForbidden();

        $this->actingAs($this->exploitant)->post(route('sauvegardes.restaurations.store'), [
            'sauvegarde' => $s->ulid, 'suffixe' => 'controle', 'motif' => 'Contrôle annuel',
        ])->assertRedirect();
        $d = RestaurationDemande::sole();
        $this->assertSame('gestok_restauration_controle', $d->base_cible);

        $this->actingAs($this->exploitant)->patch(route('sauvegardes.restaurations.decider', $d), ['decision' => 'approuver'])->assertForbidden();
        $this->actingAs($this->approbateur)->get(route('sauvegardes.restaurations.show', $d))->assertOk()->assertSee('Approuver');
        $this->actingAs($this->approbateur)->patch(route('sauvegardes.restaurations.decider', $d), ['decision' => 'refuser'])
            ->assertSessionHasErrors('motif');
        $this->actingAs($this->approbateur)->patch(route('sauvegardes.restaurations.decider', $d), ['decision' => 'approuver'])
            ->assertSessionHas('success');

        $this->assertSame(RestaurationDemande::APPROUVEE, $d->fresh()->statut);
        $this->assertSame($this->approbateur->id, $d->fresh()->approbateur_id);
        $this->assertSame(0, \App\Models\Restauration::count(), 'Le web n’exécute jamais la restauration.');
    }

    public function test_cumul_des_roles_n_autorise_pas_l_auto_approbation(): void
    {
        $double = $this->compte(['Demandeur', 'ExploitantSauvegarde', 'ApprobateurRestauration']);
        $s = $this->fictive();
        $this->actingAs($double)->post(route('sauvegardes.restaurations.store'), ['sauvegarde' => $s->ulid, 'suffixe' => 'auto', 'motif' => 'Essai']);
        $d = RestaurationDemande::sole();

        $this->actingAs($double)->get(route('sauvegardes.restaurations.show', $d))->assertSee('doit être approuvée par une autre personne');
        $this->actingAs($double)->patch(route('sauvegardes.restaurations.decider', $d), ['decision' => 'approuver'])->assertSessionHas('error');

        $this->assertSame(RestaurationDemande::EN_ATTENTE, $d->fresh()->statut);
    }

    public function test_demande_de_restauration_refusee_vers_un_nom_invalide(): void
    {
        $s = $this->fictive();
        foreach (['Majuscules', '../x', 'a b', ''] as $suffixe) {
            $this->actingAs($this->exploitant)->post(route('sauvegardes.restaurations.store'), ['sauvegarde' => $s->ulid, 'suffixe' => $suffixe, 'motif' => 'x'])
                ->assertSessionHasErrors('suffixe');
        }
        $this->actingAs($this->exploitant)->post(route('sauvegardes.restaurations.store'), ['sauvegarde' => $s->ulid, 'suffixe' => 'ok'])
            ->assertSessionHasErrors('motif');
        $this->assertSame(0, RestaurationDemande::count());
    }

    public function test_sauvegarde_manuelle_mise_en_file_et_tracee(): void
    {
        $this->actingAs($this->exploitant)->post(route('sauvegardes.store'), ['protegee' => 1])->assertSessionHasErrors('motif');

        $this->actingAs($this->exploitant)->post(route('sauvegardes.store'), ['motif' => 'Avant clôture', 'protegee' => 1])->assertRedirect();

        $s = Sauvegarde::sole();
        $this->assertSame(Sauvegarde::EN_ATTENTE, $s->statut);
        $this->assertTrue($s->protegee);
        $this->assertSame($this->exploitant->id, $s->demandee_par);
        $this->assertSame([], glob((new StockageSauvegardes())->archives().'/*'), 'Aucun export lancé par le web.');
        $this->assertSame('sauvegarde_demandee', HistoriqueSauvegarde::sole()->action);
    }

    public function test_verification_protection_et_suppression(): void
    {
        SauvegardeParametres::courants()->forceFill(['minimum_verifiees' => 1])->save();
        $s = $this->fictive();
        $this->fictive();

        $this->actingAs($this->exploitant)->post(route('sauvegardes.verifier', $s), ['niveau' => 'complete'])->assertSessionHas('success');
        $this->actingAs($this->exploitant)->post(route('sauvegardes.verifier', $s), ['niveau' => 'complete'])->assertSessionHas('warning');
        $this->assertSame(SauvegardeVerification::DEMANDEE, SauvegardeVerification::sole()->statut);

        $this->actingAs($this->exploitant)->patch(route('sauvegardes.proteger', $s), ['protegee' => 1])->assertSessionHasErrors('motif');
        $this->actingAs($this->exploitant)->patch(route('sauvegardes.proteger', $s), ['protegee' => 1, 'motif' => 'Clôture'])->assertSessionHas('success');
        $this->actingAs($this->exploitant)->delete(route('sauvegardes.destroy', $s), ['motif' => 'Nettoyage'])->assertSessionHas('error');
        $this->assertSame(Sauvegarde::VERIFIEE, $s->fresh()->statut);

        $this->actingAs($this->exploitant)->patch(route('sauvegardes.proteger', $s), ['protegee' => 0, 'motif' => 'Fin'])->assertSessionHas('success');
        $this->actingAs($this->exploitant)->delete(route('sauvegardes.destroy', $s), ['motif' => 'Nettoyage'])->assertRedirect(route('sauvegardes.historique'));
        $this->assertSame(Sauvegarde::SUPPRIMEE, $s->fresh()->statut);
        $this->assertFileDoesNotExist((new StockageSauvegardes())->cheminArchive($s->ulid));
        $this->assertSame(['verification_demandee', 'protection', 'deprotection', 'suppression'], HistoriqueSauvegarde::orderBy('id')->pluck('action')->all());
    }

    public function test_politiques_et_reglages(): void
    {
        $this->actingAs($this->exploitant)->post(route('sauvegardes.politiques.store'), [
            'nom' => 'Hebdo', 'frequence' => 'hebdomadaire', 'heure' => '23:15', 'active' => 1,
            'conserver_quotidiennes' => 0, 'conserver_hebdomadaires' => 8, 'conserver_mensuelles' => 6,
        ])->assertSessionHasErrors('jours');

        $this->actingAs($this->exploitant)->post(route('sauvegardes.politiques.store'), [
            'nom' => 'Hebdo', 'frequence' => 'hebdomadaire', 'jours' => [1, 5], 'heure' => '23:15', 'active' => 1, 'jour_du_mois' => 9,
            'conserver_quotidiennes' => 0, 'conserver_hebdomadaires' => 8, 'conserver_mensuelles' => 6,
        ])->assertRedirect(route('sauvegardes.politiques.index'));
        $p = SauvegardePolitique::sole();
        $this->assertSame([1, 5], $p->jours);
        $this->assertNull($p->jour_du_mois);
        $this->assertTrue($p->prochaine_execution_le->isFuture());
        $this->assertSame($this->exploitant->id, $p->modifie_par);

        $this->actingAs($this->exploitant)->put(route('sauvegardes.politiques.update', $p), [
            'nom' => 'Hebdo', 'frequence' => 'mensuelle', 'jour_du_mois' => 1, 'heure' => '01:00', 'active' => 0,
            'conserver_quotidiennes' => 0, 'conserver_hebdomadaires' => 0, 'conserver_mensuelles' => 12,
        ])->assertRedirect();
        $this->assertFalse($p->fresh()->active);
        $this->assertNull($p->fresh()->prochaine_execution_le, 'Politique inactive : aucune échéance.');

        $this->actingAs($this->exploitant)->put(route('sauvegardes.parametres.update'), [
            'minimum_verifiees' => 5, 'conservation_manuelles_jours' => 60, 'seuil_alerte_pourcent' => 20, 'seuil_alerte_mo' => 4096,
        ])->assertRedirect();
        $this->assertSame(5, (int) SauvegardeParametres::courants()->minimum_verifiees);

        $this->assertSame(['politique_creee', 'politique_modifiee', 'parametres_modifies'], HistoriqueSauvegarde::orderBy('id')->pluck('action')->all());
    }

    public function test_aucune_route_de_telechargement_ni_d_execution(): void
    {
        $routes = collect(Route::getRoutes()->getRoutes())->filter(fn ($r) => str_starts_with($r->uri(), 'sauvegardes'));

        $this->assertNotEmpty($routes);
        foreach ($routes as $r) {
            $this->assertDoesNotMatchRegularExpression('/telecharg|download|fichier|archive|executer|essai/i', $r->uri().' '.$r->getName());
            $this->assertContains('can:consulter-sauvegardes', $r->gatherMiddleware());
        }
    }

    public function test_journal_d_audit_affiche_le_domaine_sauvegardes(): void
    {
        $this->actingAs($this->exploitant)->post(route('sauvegardes.store'), ['motif' => 'Trace audit']);
        $auditeur = $this->compte(['Demandeur', 'JournalAudit']);

        $this->actingAs($auditeur)->get(route('journal-audit.index', ['domaine' => 'sauvegardes']))
            ->assertOk()->assertSee('Sauvegarde manuelle demandée');
    }
}

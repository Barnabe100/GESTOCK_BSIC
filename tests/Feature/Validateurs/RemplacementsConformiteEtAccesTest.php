<?php

namespace Tests\Feature\Validateurs;

use App\Models\Agence;
use App\Models\Article;
use App\Models\ArticleDemande;
use App\Models\Demande;
use App\Models\InterimValidation;
use App\Models\User;
use App\Services\DesignationSuperieur;
use App\Services\GestionInterims;
use App\TableauxDeBord\Espaces;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Décision A (01/12/2026) : révocation des remplacements inter-entités
 * (mise en conformité contrôlée et idempotente, historique conservé).
 * Décision B : accès temporaire du remplaçant à l'espace Supérieur, limité au
 * périmètre du titulaire remplacé et retiré à la fin ou à la révocation.
 */
class RemplacementsConformiteEtAccesTest extends TestCase
{
    use RefreshDatabase;

    private Agence $agence;

    private Agence $autreAgence;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-12-01 10:00:00');
        $this->seed(RolesAndPermissionsSeeder::class);
        $this->agence = Agence::factory()->create();
        $this->autreAgence = Agence::factory()->create();
        $this->admin = User::factory()->create(['agence_id' => $this->agence->id, 'email' => 'admin.conformite@example.test']);
        $this->admin->assignRole('Admin');
    }

    private function membre(?Agence $agence = null, array $attr = [], array $roles = ['Demandeur']): User
    {
        $u = User::factory()->create(array_merge(['agence_id' => ($agence ?? $this->agence)->id, 'bloque' => 0], $attr));
        $u->assignRole($roles);

        return $u;
    }

    private function titulaire(?Agence $agence = null): User
    {
        $u = $this->membre($agence);
        app(DesignationSuperieur::class)->designer($u, $this->admin);

        return $u->fresh();
    }

    private function interim(User $remplacant, ?User $remplace, Agence $entite, string $debut, string $fin, array $attr = []): InterimValidation
    {
        return InterimValidation::forceCreate(array_merge(['entite_type' => 'agence', 'entite_id' => $entite->id, 'user_id' => $remplacant->id,
            'remplace_id' => $remplace?->id, 'debut_le' => $debut, 'fin_le' => $fin, 'designe_par' => $this->admin->id], $attr));
    }

    private function demande(User $auteur, array $attr = []): Demande
    {
        $d = Demande::factory()->create(array_merge(['user_id' => $auteur->id, 'statut' => 'En attente supérieur'], $attr));
        ArticleDemande::factory()->create(['demande_id' => $d->id, 'article_id' => Article::factory()->create()->id, 'quantite' => 1]);

        return $d->fresh();
    }

    private function valider(User $par, Demande $d)
    {
        return $this->actingAs($par)->from('/demandes-a-valider')->put(route('demandes.valider.superieur', $d));
    }

    // ================= Décision A : mise en conformité =================

    public function test_mise_en_conformite_revoque_les_inter_entites_actifs_et_conserve_le_reste(): void
    {
        $t = $this->titulaire();
        $x = $this->titulaire($this->autreAgence);
        $actifInter = $this->interim($x, null, $this->agence, '2026-11-25', '2026-12-20');           // intérim antérieur en vigueur
        $aVenirInter = $this->interim($x, null, $this->agence, '2026-12-21', '2026-12-28');          // à venir
        $termineInter = $this->interim($x, null, $this->agence, '2026-11-01', '2026-11-20');         // terminé : conservé tel quel
        $dejaRevoque = $this->interim($x, null, $this->agence, '2026-11-25', '2026-12-30', ['revoque_le' => '2026-11-28 10:00:00']);
        $r = $this->membre();
        $conforme = $this->interim($r, $t, $this->agence, '2026-11-30', '2026-12-10');              // même entité : conservé
        $deplace = $this->membre();
        $t2 = $this->titulaire();
        $devenuInter = $this->interim($deplace, $t2, $this->agence, '2026-12-11', '2026-12-15');     // remplaçant muté ensuite
        $deplace->forceFill(['agence_id' => $this->autreAgence->id])->save();

        $this->assertEqualsCanonicalizing([$actifInter->id, $aVenirInter->id, $devenuInter->id],
            GestionInterims::remplacementsInterEntitesActifs()->pluck('id')->all());

        // Simulation : aucune modification.
        $this->artisan('gestok:remplacements-inter-entites')->expectsOutputToContain('3 remplacement(s) inter-entités actif(s)')->assertSuccessful();
        $this->assertSame(0, InterimValidation::whereNotNull('revoque_le')->where('id', '!=', $dejaRevoque->id)->count());

        // Application : auteur obligatoire et autorisé, puis confirmation.
        $this->artisan('gestok:remplacements-inter-entites', ['--appliquer' => true])->assertFailed();
        $this->artisan('gestok:remplacements-inter-entites', ['--appliquer' => true, '--par' => $r->email])->assertFailed();
        $this->artisan('gestok:remplacements-inter-entites', ['--appliquer' => true, '--par' => $this->admin->email])
            ->expectsConfirmation('Révoquer ces 3 remplacement(s), avec le motif « '.GestionInterims::MOTIF_CONFORMITE.' » ?', 'no')->assertSuccessful();
        $this->assertNull($actifInter->fresh()->revoque_le, 'refus de confirmation : rien n’est modifié');

        $this->artisan('gestok:remplacements-inter-entites', ['--appliquer' => true, '--par' => $this->admin->email])
            ->expectsConfirmation('Révoquer ces 3 remplacement(s), avec le motif « '.GestionInterims::MOTIF_CONFORMITE.' » ?', 'yes')
            ->expectsOutputToContain('3 remplacement(s) révoqué(s)')->assertSuccessful();

        foreach ([$actifInter, $aVenirInter, $devenuInter] as $i) {
            $i->refresh();
            $this->assertSame([$this->admin->id, GestionInterims::MOTIF_CONFORMITE], [(int) $i->revoque_par, $i->motif_revocation]);
            $this->assertSame('2026-12-01', $i->revoque_le->toDateString());
        }
        $this->assertNull($termineInter->fresh()->revoque_le, 'terminé : non révoqué');
        $this->assertSame('2026-11-28', $dejaRevoque->fresh()->revoque_le->toDateString(), 'révocation antérieure intacte');
        $this->assertNull($dejaRevoque->fresh()->motif_revocation);
        $this->assertNull($conforme->fresh()->revoque_le, 'remplacement conforme actif');
        $this->assertSame(6, InterimValidation::count(), 'rien n’est supprimé');

        // Seconde exécution : rien de plus, historiques inchangés.
        $instantane = InterimValidation::orderBy('id')->get(['id', 'revoque_le', 'revoque_par', 'motif_revocation', 'updated_at'])->toArray();
        $this->travel(5)->minutes();
        $this->artisan('gestok:remplacements-inter-entites', ['--appliquer' => true, '--par' => $this->admin->email])
            ->expectsOutputToContain('Aucun remplacement inter-entités actif')->assertSuccessful();
        $this->assertSame($instantane, InterimValidation::orderBy('id')->get(['id', 'revoque_le', 'revoque_par', 'motif_revocation', 'updated_at'])->toArray());
    }

    public function test_droits_du_remplacant_retires_et_du_titulaire_restaures(): void
    {
        $t = $this->titulaire();
        $x = $this->titulaire($this->autreAgence);
        $r = $this->membre();
        $inter = $this->interim($r, $t, $this->agence, '2026-11-30', '2026-12-10');
        $d = $this->demande($this->membre());

        // Le remplaçant est muté dans une autre agence : le remplacement devient inter-entités.
        $r->forceFill(['agence_id' => $this->autreAgence->id])->save();
        $this->assertFalse(GestionInterims::estRemplacantEnVigueur($r->fresh()));
        $this->assertFalse(GestionInterims::estSuspendu($t), 'le titulaire retrouve sa place');

        $this->artisan('gestok:remplacements-inter-entites', ['--appliquer' => true, '--par' => $this->admin->email])
            ->expectsConfirmation('Révoquer ces 1 remplacement(s), avec le motif « '.GestionInterims::MOTIF_CONFORMITE.' » ?', 'yes')->assertSuccessful();
        $this->assertNotNull($inter->fresh()->revoque_le);

        $this->actingAs($r->fresh())->get(route('demandes.superieur'))->assertForbidden();
        $this->valider($r->fresh(), $d)->assertForbidden();
        $this->valider($x, $d)->assertForbidden();
        $this->valider($t, $d)->assertSessionHas('success', 'Demande validée.');
        $this->assertTrue((bool) $t->fresh()->superieur, 'affectation permanente inchangée');
    }

    public function test_affichage_des_remplacements_inter_entites_et_du_motif(): void
    {
        $x = $this->titulaire($this->autreAgence);
        $this->titulaire();
        $this->interim($x, null, $this->agence, '2026-11-25', '2026-12-20');
        $this->actingAs($this->admin)->get(route('interims.index'))->assertOk()->assertSee('Sans effet : inter-entités');

        app(GestionInterims::class)->mettreEnConformite($this->admin);
        $this->actingAs($this->admin)->get(route('interims.index'))->assertSee('Révoqué')->assertSee(GestionInterims::MOTIF_CONFORMITE);
    }

    // ================= Décision B : accès temporaire à l'espace Supérieur =================

    public function test_remplacant_sans_role_superieur_accede_a_l_espace_pendant_la_periode(): void
    {
        $t = $this->titulaire();
        $r = $this->membre(null, [], ['Demandeur', 'Consultant']);
        $this->interim($r, $t, $this->agence, '2026-11-30', '2026-12-05');
        $this->assertFalse($r->hasRole('Superieur'));

        $vue = $this->actingAs($r)->get(route('dashboard'))->assertOk()->original->getData();
        $this->assertContains('superieur', array_column($vue['onglets'], 'espace'));
        $this->assertSame(['superieur', 'consultant', 'demandeur'], Espaces::accessibles($r), 'priorité générale inchangée');

        $d = $this->actingAs($r)->get(route('dashboard', ['espace' => 'superieur']))->assertOk()->original->getData()['d'];
        $this->assertSame([], array_filter($d['perimetre']['remplacements'], fn ($p) => $p['fin']->toDateString() !== '2026-12-05'));
        $this->assertCount(1, $d['perimetre']['remplacements']);
        $this->assertNull($d['perimetre']['titulaire'], 'aucun périmètre propre : seulement celui du titulaire remplacé');
        $this->assertFalse($r->fresh()->hasRole('Superieur'), 'aucun rôle permanent attribué');
    }

    public function test_perimetre_exact_et_decisions_controlees_cote_serveur(): void
    {
        $t = $this->titulaire();
        $this->titulaire($this->autreAgence);
        $r = $this->membre();
        $this->interim($r, $t, $this->agence, '2026-11-30', '2026-12-05');

        $dansPerimetre = $this->demande($this->membre(), ['objet' => 'Dans le périmètre']);
        $horsPerimetre = $this->demande($this->membre($this->autreAgence), ['objet' => 'Autre agence']);
        $sienne = $this->demande($r, ['objet' => 'Sa propre demande']);

        $d = $this->actingAs($r)->get(route('dashboard', ['espace' => 'superieur']))->assertOk()->original->getData()['d'];
        $this->assertSame(['Dans le périmètre'], array_column($d['file'], 'objet'), 'ni autre agence ni sa propre demande');
        $this->assertSame(2, $d['circuit']['superieur']['total'], 'circuit limité à l’entité remplacée');
        $this->assertNull($this->actingAs($r)->get(route('dashboard', ['espace' => 'superieur', 'etape' => 'superieur']))->original->getData()['d']['etape_choisie']['lignes'][2] ?? null);
        $this->actingAs($r)->get(route('dashboard', ['espace' => 'superieur']))->assertDontSee('Autre agence');

        $liste = $this->actingAs($r)->get(route('demandes.superieur'))->assertOk()->viewData('enAttente')->pluck('objet')->all();
        $this->assertNotContains('Autre agence', $liste);

        $this->actingAs($r)->get(route('demandes.show', $horsPerimetre))->assertForbidden();
        $this->valider($r, $horsPerimetre)->assertForbidden();
        $this->valider($r, $sienne)->assertForbidden();
        $this->actingAs($r)->put(route('demandes.rejeter.superieur', $sienne), ['commentaire' => 'x'])->assertForbidden();
        $this->valider($t, $dansPerimetre)->assertForbidden();   // titulaire remplacé
        $this->valider($r, $dansPerimetre)->assertSessionHas('success', 'Demande validée.');
    }

    public function test_acces_refuse_hors_periode_apres_revocation_et_pour_un_compte_bloque(): void
    {
        $t = $this->titulaire();
        $r = $this->membre();
        $i = $this->interim($r, $t, $this->agence, '2026-12-03', '2026-12-05');
        $d = $this->demande($this->membre());
        $acces = fn () => $this->actingAs($r->fresh())->get(route('dashboard', ['espace' => 'superieur']))->status();

        $this->assertSame(403, $acces(), 'avant la période');
        $this->travelTo('2026-12-04 09:00:00');
        $this->assertSame(200, $acces(), 'pendant la période');

        // Compte bloqué : session révoquée par le middleware existant (redirection vers la connexion).
        $r->forceFill(['bloque' => 1])->save();
        $this->assertContains($acces(), [302, 403], 'compte bloqué');
        $this->assertFalse(Espaces::autorise($r->fresh(), 'superieur'));
        $r->forceFill(['bloque' => 0])->save();

        app(GestionInterims::class)->revoquer($i, $this->admin, 'Fin anticipée');
        $this->assertSame(403, $acces(), 'après révocation');
        $this->assertNotContains('superieur', array_column($this->actingAs($r->fresh())->get(route('dashboard'))->original->getData()['onglets'], 'espace'));
        $this->actingAs($r->fresh())->get(route('demandes.superieur'))->assertForbidden();
        $this->assertSame('Fin anticipée', $i->fresh()->motif_revocation);

        // Nouveau remplacement, puis fin de période : accès retiré, titulaire restauré.
        $this->interim($r, $t, $this->agence, '2026-12-04', '2026-12-04');
        $this->assertSame(200, $acces());
        $this->travelTo('2026-12-05 08:00:00');
        $this->assertSame(403, $acces(), 'après la fin');
        $this->valider($t, $d)->assertSessionHas('success', 'Demande validée.');
    }

    public function test_autres_profils_et_multiroles_inchanges(): void
    {
        $t = $this->titulaire();
        $sa = $this->membre(null, [], ['SuperAdmin']);
        $gest = $this->membre(null, [], ['Gestionnaire', 'Demandeur']);
        $this->assertSame(['superadmin'], Espaces::accessibles($sa));
        $this->assertSame(['gestionnaire', 'demandeur'], Espaces::accessibles($gest));

        // Un gestionnaire désigné remplaçant obtient l'onglet Supérieur pendant la période, sans perdre son espace.
        $this->interim($gest, $t, $this->agence, '2026-11-30', '2026-12-05');
        $this->assertSame(['gestionnaire', 'superieur', 'demandeur'], Espaces::accessibles($gest->fresh()));
        $this->assertSame('gestionnaire', Espaces::principal($gest->fresh()));
        $this->assertSame(['superadmin'], Espaces::accessibles($sa), 'SuperAdmin : aucun espace métier sans rôle');

        // Un remplaçant d'une autre entité (non conforme) n'obtient rien.
        $x = $this->membre($this->autreAgence);
        $this->interim($x, $t, $this->agence, '2026-11-30', '2026-12-05');
        $this->assertSame(['demandeur'], Espaces::accessibles($x));
        $this->actingAs($x)->get(route('dashboard', ['espace' => 'superieur']))->assertForbidden();
    }
}

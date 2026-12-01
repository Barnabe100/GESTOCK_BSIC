<?php

namespace Tests\Feature\Validateurs;

use App\Models\Agence;
use App\Models\Article;
use App\Models\ArticleDemande;
use App\Models\Demande;
use App\Models\Departement;
use App\Models\InterimValidation;
use App\Models\User;
use App\Organisation\RefusOrganisation;
use App\Services\DesignationSuperieur;
use App\Services\GestionInterims;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Décision du 01/12/2026 : au plus deux validateurs POSSIBLES par entité
 * (agence, ou département au siège), appartenant à l'entité ; un remplaçant
 * temporaire de la même entité prend la place du titulaire remplacé pendant
 * une période bornée, sans troisième validateur, sans modifier
 * l'affectation, avec historique. Contrôles côté serveur.
 */
class ValidateursEtRemplacementsTest extends TestCase
{
    use RefreshDatabase;

    private Agence $agence;

    private Agence $autreAgence;

    private Departement $departement;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-12-01 10:00:00');
        $this->seed(RolesAndPermissionsSeeder::class);
        $this->agence = Agence::factory()->create();
        $this->autreAgence = Agence::factory()->create();
        $siege = Agence::factory()->siege()->create();
        $this->departement = Departement::factory()->create(['agence_id' => $siege->id]);
        $this->admin = User::factory()->create(['agence_id' => $siege->id, 'departement_id' => $this->departement->id]);
        $this->admin->assignRole('Admin');
    }

    private function membre(?Agence $agence = null, array $attr = []): User
    {
        $u = User::factory()->create(array_merge(['agence_id' => ($agence ?? $this->agence)->id, 'bloque' => 0], $attr));
        $u->assignRole('Demandeur');

        return $u;
    }

    private function titulaire(?Agence $agence = null, array $attr = []): User
    {
        $u = $this->membre($agence, $attr);
        app(DesignationSuperieur::class)->designer($u, $this->admin);

        return $u->fresh();
    }

    private function remplacer(User $titulaire, User $remplacant, string $debut = '2026-12-01', string $fin = '2026-12-10')
    {
        return $this->actingAs($this->admin)->from(route('interims.index'))->post(route('interims.store'),
            ['remplace_id' => $titulaire->id, 'user_id' => $remplacant->id, 'debut_le' => $debut, 'fin_le' => $fin, 'motif' => 'Congé']);
    }

    private function demande(User $auteur): Demande
    {
        $d = Demande::factory()->create(['user_id' => $auteur->id, 'statut' => 'En attente supérieur']);
        ArticleDemande::factory()->create(['demande_id' => $d->id, 'article_id' => Article::factory()->create()->id, 'quantite' => 1]);

        return $d->fresh();
    }

    private function valider(User $par, Demande $d)
    {
        return $this->actingAs($par)->from('/demandes-a-valider')->put(route('demandes.valider.superieur', $d));
    }

    private function possibles(array $entite): array
    {
        return GestionInterims::validateursPossibles($entite)->pluck('id')->sort()->values()->all();
    }

    // ---------------- Deux validateurs au plus, de l'entité ----------------

    public function test_deux_validateurs_par_agence_acceptes_le_troisieme_refuse(): void
    {
        $a = $this->titulaire();
        $b = $this->titulaire();
        $this->assertSame([$a->id, $b->id], $this->possibles(['agence', $this->agence->id]));

        // Troisième : refusé, par le service comme par le formulaire de création.
        $c = $this->membre();
        try {
            app(DesignationSuperieur::class)->designer($c, $this->admin);
            $this->fail('Troisième validateur accepté');
        } catch (RefusOrganisation $e) {
            $this->assertSame(DesignationSuperieur::MESSAGE_COMPLET, $e->getMessage());
        }
        $this->actingAs($this->admin)->from('/users/create')->post(route('users.store'), ['name' => 'X', 'prenom' => 'Y', 'email' => 'trois@exemple.test',
            'password' => 'MotDePasse#2026', 'password_confirmation' => 'MotDePasse#2026', 'agence_id' => $this->agence->id, 'superieur' => 1])
            ->assertSessionHas('error', DesignationSuperieur::MESSAGE_COMPLET);
        $this->assertDatabaseMissing('users', ['email' => 'trois@exemple.test']);
        $this->assertCount(2, DesignationSuperieur::titulaires(['agence', $this->agence->id]));
    }

    public function test_deux_validateurs_par_departement_acceptes_le_troisieme_refuse(): void
    {
        $siege = $this->departement->agence;
        $attr = ['departement_id' => $this->departement->id];
        $this->titulaire($siege, $attr);
        $this->titulaire($siege, $attr);

        $this->expectException(RefusOrganisation::class);
        $this->titulaire($siege, $attr);
    }

    public function test_un_utilisateur_d_une_autre_entite_ne_devient_pas_validateur_de_l_entite(): void
    {
        $a = $this->titulaire();
        $this->titulaire();
        $exterieur = $this->titulaire($this->autreAgence);

        // Rattaché à l'agence complète, il ne peut pas y rester validateur.
        $this->actingAs($this->admin)->from('/users')->put(route('users.update', $exterieur), ['name' => $exterieur->name, 'prenom' => $exterieur->prenom,
            'email' => $exterieur->email, 'agence_id' => $this->agence->id, 'roles' => ['Demandeur'], 'superieur' => 1])
            ->assertSessionHas('error', DesignationSuperieur::MESSAGE_COMPLET);
        $this->assertSame($this->autreAgence->id, (int) $exterieur->fresh()->agence_id, 'modification annulée');

        // Désignation « à la place » d'un titulaire d'une autre entité : refusée.
        $this->expectException(RefusOrganisation::class);
        app(DesignationSuperieur::class)->designer($this->membre($this->autreAgence), $this->admin, $a);
    }

    // ---------------- Remplacements ----------------

    public function test_remplacant_de_la_meme_entite_prend_la_place_du_titulaire(): void
    {
        $a = $this->titulaire();
        $b = $this->titulaire();
        $r = $this->membre();
        $entite = ['agence', $this->agence->id];

        $this->remplacer($a, $r)->assertSessionHas('success', 'Remplaçant temporaire désigné.');

        // Toujours deux validateurs possibles : B et le remplaçant ; A suspendu.
        $this->assertSame(collect([$b->id, $r->id])->sort()->values()->all(), $this->possibles($entite));
        $this->assertTrue(GestionInterims::estSuspendu($a));

        $d = $this->demande($this->membre());
        $this->valider($a, $d)->assertForbidden();
        $this->actingAs($r)->get(route('demandes.superieur'))->assertOk();
        $this->actingAs($r)->get(route('mes.demandes'))->assertSee(route('demandes.superieur'), false);
        $this->valider($r, $d)->assertSessionHas('success', 'Demande validée.');

        // Affectation initiale inchangée.
        $this->assertTrue((bool) $a->fresh()->superieur);
        $this->assertTrue($a->fresh()->hasRole('Superieur'));
        $this->assertFalse((bool) $r->fresh()->superieur);
        $this->assertFalse($r->fresh()->hasRole('Superieur'));
    }

    public function test_remplacant_d_une_autre_entite_refuse_et_aucun_troisieme_validateur(): void
    {
        $a = $this->titulaire();
        $b = $this->titulaire();
        $r = $this->membre();

        $this->remplacer($a, $this->membre($this->autreAgence))->assertSessionHas('error', GestionInterims::MESSAGE_AUTRE_ENTITE);
        $this->remplacer($a, $b)->assertSessionHas('error', GestionInterims::MESSAGE_DEJA_TITULAIRE);
        $this->remplacer($a, $this->membre(null, ['bloque' => 1]))->assertSessionHas('error', GestionInterims::MESSAGE_INELIGIBLE);
        $this->remplacer($a, $this->membre(null, ['desactive_le' => now()]))->assertSessionHas('error', GestionInterims::MESSAGE_INELIGIBLE);
        $this->assertSame(0, InterimValidation::count());

        // Pendant un remplacement, le remplaçant ne peut pas devenir titulaire (troisième place).
        $this->remplacer($a, $r)->assertSessionHas('success');
        app(DesignationSuperieur::class)->retirer($b, $this->admin);
        try {
            app(DesignationSuperieur::class)->designer($r, $this->admin);
            $this->fail('Le remplaçant est devenu titulaire');
        } catch (RefusOrganisation $e) {
            $this->assertSame(DesignationSuperieur::MESSAGE_REMPLACANT_EN_COURS, $e->getMessage());
        }
        $this->assertLessThanOrEqual(2, count($this->possibles(['agence', $this->agence->id])));
    }

    public function test_un_interim_inter_entites_est_sans_effet(): void
    {
        $a = $this->titulaire();
        $ailleurs = $this->titulaire($this->autreAgence);
        // Décision A (01/12/2026) : un intérim inter-entités, même non encore
        // révoqué, ne donne aucun droit et n'occupe aucune place.
        InterimValidation::create(['entite_type' => 'agence', 'entite_id' => $this->agence->id, 'user_id' => $ailleurs->id,
            'debut_le' => '2026-11-25', 'fin_le' => '2026-12-20', 'designe_par' => $this->admin->id]);
        $this->assertSame([$a->id], $this->possibles(['agence', $this->agence->id]));
        $this->assertFalse(GestionInterims::estRemplacantEnVigueur($ailleurs));
        $this->valider($ailleurs, $this->demande($this->membre()))->assertForbidden();

        // Le deuxième titulaire de l'entité reste possible (deux validateurs).
        $b = $this->titulaire();
        $this->assertSame(collect([$a->id, $b->id])->sort()->values()->all(), $this->possibles(['agence', $this->agence->id]));
    }

    public function test_fin_du_remplacement_restauration_automatique_et_remplacement_expire(): void
    {
        $a = $this->titulaire();
        $r = $this->membre();
        $this->remplacer($a, $r, '2026-12-01', '2026-12-05')->assertSessionHas('success');
        $d = $this->demande($this->membre());

        $this->travelTo('2026-12-06 09:00:00');
        $this->assertFalse(GestionInterims::estSuspendu($a));
        $this->assertFalse(GestionInterims::estRemplacantEnVigueur($r));
        $this->actingAs($r)->get(route('demandes.superieur'))->assertForbidden();
        $this->actingAs($r)->get(route('mes.demandes'))->assertDontSee(route('demandes.superieur'), false);
        $this->valider($r, $d)->assertForbidden();
        $this->valider($a, $d)->assertSessionHas('success', 'Demande validée.');

        // Historique conservé, affectation intacte.
        $this->assertSame(1, InterimValidation::where('remplace_id', $a->id)->count());
        $this->assertTrue((bool) $a->fresh()->superieur);
    }

    public function test_remplacement_a_venir_sans_effet_avant_son_debut(): void
    {
        $a = $this->titulaire();
        $r = $this->membre();
        $this->remplacer($a, $r, '2026-12-03', '2026-12-05')->assertSessionHas('success');

        $this->assertFalse(GestionInterims::estSuspendu($a));
        $this->actingAs($r)->get(route('demandes.superieur'))->assertForbidden();
        $this->travelTo('2026-12-03 08:00:00');
        $this->assertTrue(GestionInterims::estSuspendu($a));
        $this->actingAs($r)->get(route('demandes.superieur'))->assertOk();
    }

    public function test_chevauchements_controles(): void
    {
        $a = $this->titulaire();
        $b = $this->titulaire();
        $r = $this->membre();
        $s = $this->membre();

        $this->remplacer($a, $r, '2026-12-01', '2026-12-10')->assertSessionHas('success');
        // Même titulaire, période chevauchante : refusé.
        $this->remplacer($a, $s, '2026-12-10', '2026-12-15')->assertSessionHas('error', GestionInterims::MESSAGE_CHEVAUCHEMENT_TITULAIRE);
        // Même remplaçant pour l'autre titulaire, période chevauchante : refusé.
        $this->remplacer($b, $r, '2026-12-05', '2026-12-08')->assertSessionHas('error', GestionInterims::MESSAGE_CHEVAUCHEMENT_REMPLACANT);
        // Périodes successives : acceptées ; les deux titulaires remplacés en même temps : deux validateurs.
        $this->remplacer($a, $s, '2026-12-11', '2026-12-15')->assertSessionHas('success');
        $this->remplacer($b, $s, '2026-12-01', '2026-12-05')->assertSessionHas('success');
        $this->assertSame(collect([$r->id, $s->id])->sort()->values()->all(), $this->possibles(['agence', $this->agence->id]));

        // Après révocation, la période redevient disponible.
        $this->actingAs($this->admin)->patch(route('interims.revoquer', InterimValidation::where('remplace_id', $a->id)->where('user_id', $r->id)->first()));
        $this->remplacer($a, $this->membre(), '2026-12-02', '2026-12-04')->assertSessionHas('success');
    }

    public function test_historique_complet_et_revocation_quand_le_titulaire_perd_sa_fonction(): void
    {
        $a = $this->titulaire();
        $r = $this->membre();
        $this->remplacer($a, $r)->assertSessionHas('success');
        $i = InterimValidation::firstOrFail();
        $this->assertSame([$a->id, $r->id, $this->admin->id, 'agence', $this->agence->id],
            [(int) $i->remplace_id, (int) $i->user_id, (int) $i->designe_par, $i->entite_type, (int) $i->entite_id]);

        // Le titulaire est désactivé : sa place disparaît, le remplacement est révoqué et tracé.
        $this->actingAs($this->admin)->delete(route('users.destroy', $a));
        $i->refresh();
        $this->assertNotNull($i->revoque_le);
        $this->assertSame($this->admin->id, (int) $i->revoque_par);
        $this->assertFalse(GestionInterims::estRemplacantEnVigueur($r));
        $this->assertNotNull($a->fresh()->desactive_le, 'compte conservé (historique de remplacement)');
        $this->assertSame(1, InterimValidation::count(), 'rien n’est supprimé');
    }

    public function test_remplacant_devenu_ineligible_rend_la_place_au_titulaire(): void
    {
        $a = $this->titulaire();
        $r = $this->membre();
        $this->remplacer($a, $r)->assertSessionHas('success');

        $r->forceFill(['bloque' => 1])->save();
        $this->assertFalse(GestionInterims::estSuspendu($a->fresh()));
        $this->assertFalse(GestionInterims::estRemplacantEnVigueur($r->fresh()));

        $r->forceFill(['bloque' => 0, 'agence_id' => $this->autreAgence->id])->save();
        $this->assertFalse(GestionInterims::estRemplacantEnVigueur($r->fresh()), 'changement d’entité');
        $this->assertSame([$a->id], $this->possibles(['agence', $this->agence->id]));
    }

    public function test_auto_validation_et_auto_rejet_toujours_interdits(): void
    {
        $a = $this->titulaire();
        $r = $this->membre();
        $this->remplacer($a, $r)->assertSessionHas('success');

        // Le remplaçant ne décide pas sa propre demande.
        $sienne = $this->demande($r);
        $this->valider($r, $sienne)->assertForbidden();
        $this->actingAs($r)->put(route('demandes.rejeter.superieur', $sienne), ['commentaire' => 'x'])->assertForbidden();
        $this->assertSame('En attente supérieur', $sienne->fresh()->statut);

        // Le titulaire remplacé ne décide pas la sienne ; son remplaçant le peut.
        $celleDuTitulaire = $this->demande($a);
        $this->valider($a, $celleDuTitulaire)->assertForbidden();
        $this->valider($r, $celleDuTitulaire)->assertSessionHas('success');
    }

    public function test_acces_directs_aux_routes(): void
    {
        $a = $this->titulaire();
        $r = $this->membre();
        $intrus = $this->membre();

        // Désignation, révocation, liste : gestion des comptes seulement.
        $this->actingAs($intrus)->get(route('interims.index'))->assertForbidden();
        $this->actingAs($intrus)->post(route('interims.store'), ['remplace_id' => $a->id, 'user_id' => $intrus->id,
            'debut_le' => '2026-12-01', 'fin_le' => '2026-12-05'])->assertForbidden();
        $this->remplacer($a, $r)->assertSessionHas('success');
        $i = InterimValidation::firstOrFail();
        $this->actingAs($r)->patch(route('interims.revoquer', $i))->assertForbidden();
        $this->actingAs($a)->patch(route('interims.revoquer', $i))->assertForbidden();
        $this->assertNull($i->fresh()->revoque_le);

        // Aucune modification de dates par une route : révoquer puis désigner.
        foreach (['put', 'patch'] as $methode) {
            $this->assertContains($this->actingAs($this->admin)->$methode('/interims-validation/'.$i->ulid, ['fin_le' => '2027-01-31'])->status(), [404, 405], 'aucune route de modification');
        }
        $this->assertSame('2026-12-10', $i->fresh()->fin_le->toDateString());

        // Un membre ordinaire n'accède pas à la liste des demandes à valider.
        $this->actingAs($intrus)->get(route('demandes.superieur'))->assertForbidden();
    }
}

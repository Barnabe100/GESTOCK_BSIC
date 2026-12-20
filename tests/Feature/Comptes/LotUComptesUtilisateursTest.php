<?php

namespace Tests\Feature\Comptes;

use App\Http\Controllers\Auth\NewPasswordController;
use App\Http\Controllers\Auth\PasswordResetLinkController;
use App\Models\Agence;
use App\Models\Departement;
use App\Models\Service;
use App\Models\User;
use App\Notifications\MotDePasseReinitialise;
use App\Policies\UserPolicy;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Lot U : gestion des comptes utilisateurs (décisions U-1 à U-8, corrections
 * C1, C2, C3, C4, C5, C7, C8).
 */
class LotUComptesUtilisateursTest extends TestCase
{
    use RefreshDatabase;

    private const ANCIEN = 'Ancien#Motdp2026';

    private const NOUVEAU = 'Nouveau#Motdp2026';

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesAndPermissionsSeeder::class);
    }

    private function compte(string|array $roles, array $attr = []): User
    {
        // Arbitrage métier : tout compte relevant du rattachement a une agence.
        $u = User::factory()->create($attr + ['password' => Hash::make(self::ANCIEN), 'agence_id' => Agence::factory()->create()->id]);
        $u->assignRole($roles);

        return $u;
    }

    /** Formulaire d'un administrateur pour un autre compte (valeurs actuelles). */
    private function formulaire(User $u, array $autres = []): array
    {
        return $autres + [
            'name' => $u->name, 'prenom' => $u->prenom, 'email' => $u->email,
            'agence_id' => $u->agence_id, 'departement_id' => $u->departement_id, 'service_id' => $u->service_id,
        ];
    }

    private function empreinte(User $u): array
    {
        $u = $u->fresh();

        return [$u->name, $u->prenom, $u->email, $u->agence_id, $u->departement_id, $u->service_id, $u->password,
            (bool) $u->force_password_change, $u->getRoleNames()->sort()->values()->all(), (bool) $u->superieur];
    }

    /* ------------------------------------------------------------------
     | U-1 : sa propre fiche
     * ------------------------------------------------------------------ */

    public function test_mon_profil_modifie_nom_et_prenom_seulement_meme_par_requete_construite(): void
    {
        $agence = Agence::factory()->create();
        $moi = $this->compte(['Admin', 'Demandeur'], ['agence_id' => $agence->id]);
        $avant = $this->empreinte($moi);

        // « Mon profil » : prénom et nom seulement ; e-mail, rattachement,
        // rôles, supérieur et mot de passe transmis sont ignorés.
        $this->actingAs($moi)->patch(route('mon.profil.update'), [
            'name' => 'Nouveau nom', 'prenom' => 'Nouveau prénom',
            'email' => 'pirate@ex.test', 'agence_id' => '', 'roles' => ['SuperAdmin'], 'superieur' => 1,
            'habilitations_envoyees' => 1, 'changer_mot_de_passe' => 1, 'password' => self::NOUVEAU, 'password_confirmation' => self::NOUVEAU,
        ])->assertRedirect(route('mon.profil'))->assertSessionHas('success', \App\Http\Controllers\ProfileController::MESSAGE_PROFIL_ENREGISTRE);

        $apres = $this->empreinte($moi);
        $this->assertSame(['Nouveau nom', 'Nouveau prénom'], [$apres[0], $apres[1]]);
        // E-mail, rattachement, mot de passe, rôles et supérieur inchangés.
        $this->assertSame(array_slice($avant, 2), array_slice($apres, 2));
    }

    public function test_sa_propre_fiche_n_ecrit_plus_rien_et_renvoie_vers_mon_profil(): void
    {
        $moi = $this->compte('Demandeur');
        $avant = $this->empreinte($moi);

        // Ni nom ni mot de passe par l'ancien chemin de la fiche personnelle.
        $this->actingAs($moi)->put(route('users.update', $moi), ['name' => 'Autre', 'prenom' => 'Autre',
            'changer_mot_de_passe' => 1, 'password' => self::NOUVEAU, 'password_confirmation' => self::NOUVEAU])
            ->assertRedirect(route('mon.profil'))->assertSessionHas('error', \App\Http\Controllers\UserController::MESSAGE_FICHE_PERSONNELLE);
        $this->assertSame($avant, $this->empreinte($moi));

        $this->actingAs($moi)->get(route('users.edit', $moi))->assertRedirect(route('mon.profil'));
    }

    public function test_mon_compte_change_le_mot_de_passe_selon_la_politique(): void
    {
        $moi = $this->compte('Demandeur', ['force_password_change' => 0]);

        // Trop faible : refus, rien d'écrit.
        $this->actingAs($moi)->from(route('profile.edit'))->put(route('password.update'), ['current_password' => self::ANCIEN,
            'password' => 'faible12', 'password_confirmation' => 'faible12'])
            ->assertRedirect(route('profile.edit'))->assertSessionHasErrorsIn('updatePassword', 'password');
        $this->assertTrue(Hash::check(self::ANCIEN, $moi->fresh()->password));

        // Mot de passe actuel erroné : refus.
        $this->actingAs($moi)->from(route('profile.edit'))->put(route('password.update'), ['current_password' => 'Erreur#Motdp2026',
            'password' => self::NOUVEAU, 'password_confirmation' => self::NOUVEAU])
            ->assertSessionHasErrorsIn('updatePassword', 'current_password');

        // Identique à l'actuel : refusé.
        $this->actingAs($moi)->from(route('profile.edit'))->put(route('password.update'), ['current_password' => self::ANCIEN,
            'password' => self::ANCIEN, 'password_confirmation' => self::ANCIEN])
            ->assertSessionHasErrorsIn('updatePassword', ['password' => \App\Http\Controllers\Auth\PasswordController::MESSAGE_MOT_DE_PASSE_IDENTIQUE]);

        // Conforme : changé, obligation levée, changement journalisé (jamais le mot de passe).
        $this->actingAs($moi)->from(route('profile.edit'))->put(route('password.update'), ['current_password' => self::ANCIEN,
            'password' => self::NOUVEAU, 'password_confirmation' => self::NOUVEAU])
            ->assertRedirect(route('profile.edit'))->assertSessionHas('status', 'password-updated');
        $this->assertTrue(Hash::check(self::NOUVEAU, $moi->fresh()->password));
        $this->assertFalse((bool) $moi->fresh()->force_password_change);
        $trace = \App\Models\HistoriqueCompte::where('user_id', $moi->id)->where('action', 'changement_mot_de_passe')->sole();
        $this->assertSame((int) $moi->id, (int) $trace->effectue_par);
        $this->assertStringNotContainsString(self::NOUVEAU, json_encode($trace->toArray()));
    }

    public function test_mon_profil_et_mon_compte_sans_fonction_redondante(): void
    {
        $moi = $this->compte(['Admin', 'Demandeur']);

        $profil = $this->actingAs($moi)->get(route('mon.profil'))->assertOk()->getContent();
        $this->assertStringContainsString('name="name"', $profil);
        $this->assertStringContainsString('name="prenom"', $profil);
        $this->assertStringNotContainsString('name="email"', $profil);
        $this->assertStringNotContainsString('name="agence_id"', $profil);
        $this->assertStringNotContainsString('name="roles[]"', $profil);
        $this->assertStringNotContainsString('type="password"', $profil, 'Aucun changement de mot de passe dans Mon profil.');

        $compte = $this->actingAs($moi)->get(route('profile.edit'))->assertOk()->getContent();
        $this->assertStringContainsString('name="current_password"', $compte);
        $this->assertStringContainsString('autocomplete="new-password"', $compte);
        $this->assertStringNotContainsString('name="name"', $compte, 'Aucune information personnelle dans Mon compte.');
        $this->assertStringNotContainsString('name="prenom"', $compte);
        $this->assertStringNotContainsString('name="email"', $compte);
    }

    /* ------------------------------------------------------------------
     | U-3, C1 : compte d'un autre utilisateur
     * ------------------------------------------------------------------ */

    public function test_trois_scenarios_informations_seules_mot_de_passe_seul_et_les_deux(): void
    {
        $admin = $this->compte('Admin');
        $cible = $this->compte(['Demandeur', 'Gestionnaire']);
        $hash = $cible->password;

        // 1. Informations seules : mot de passe et obligation inchangés, même si un mot de passe est transmis sans la case.
        $this->actingAs($admin)->put(route('users.update', $cible), $this->formulaire($cible, ['name' => 'Modifié',
            'password' => 'Ignore#Motdp2026', 'password_confirmation' => 'Autre#Motdp2026']))->assertRedirect(route('users.index'));
        $cible->refresh();
        $this->assertSame(['Modifié', $hash, false], [$cible->name, $cible->password, (bool) $cible->force_password_change]);
        $this->assertSame(['Demandeur', 'Gestionnaire'], $cible->getRoleNames()->sort()->values()->all());

        // 2. Mot de passe seul : changé, changement imposé à la prochaine connexion (U-2).
        $this->actingAs($admin)->put(route('users.update', $cible), $this->formulaire($cible, ['changer_mot_de_passe' => 1,
            'password' => self::NOUVEAU, 'password_confirmation' => self::NOUVEAU]))->assertRedirect(route('users.index'));
        $cible->refresh();
        $this->assertSame('Modifié', $cible->name);
        $this->assertTrue(Hash::check(self::NOUVEAU, $cible->password));
        $this->assertTrue((bool) $cible->force_password_change);

        // 3. Les deux.
        $this->actingAs($admin)->put(route('users.update', $cible), $this->formulaire($cible, ['prenom' => 'Ensemble',
            'changer_mot_de_passe' => 1, 'password' => 'Troisieme#Motdp1', 'password_confirmation' => 'Troisieme#Motdp1']))
            ->assertRedirect(route('users.index'));
        $cible->refresh();
        $this->assertSame('Ensemble', $cible->prenom);
        $this->assertTrue(Hash::check('Troisieme#Motdp1', $cible->password));
    }

    public function test_politique_unique_pour_un_mot_de_passe_fixe_par_un_administrateur(): void
    {
        $admin = $this->compte('Admin');
        $cible = $this->compte('Demandeur');

        foreach (['Court#1a', 'sansmajuscule#2026', 'SANSMINUSCULE#2026', 'SansChiffre#Motdp', 'SansSpecial2026a'] as $faible) {
            $this->actingAs($admin)->from('/x')->put(route('users.update', $cible), $this->formulaire($cible, ['changer_mot_de_passe' => 1,
                'password' => $faible, 'password_confirmation' => $faible]))->assertSessionHasErrors('password');
            $this->actingAs($admin)->from('/x')->post(route('users.store'), ['agence_id' => Agence::factory()->create()->id, 'name' => 'N', 'prenom' => 'P', 'email' => Str::random(8).'@ex.test',
                'password' => $faible, 'password_confirmation' => $faible])->assertSessionHasErrors('password');
        }
        $this->assertTrue(Hash::check(self::ANCIEN, $cible->fresh()->password));
        $this->assertSame(0, User::where('name', 'N')->count());

        // Création conforme : changement imposé à la première connexion.
        $this->actingAs($admin)->post(route('users.store'), ['agence_id' => Agence::factory()->create()->id, 'name' => 'N', 'prenom' => 'P', 'email' => 'nouveau@ex.test',
            'password' => self::NOUVEAU, 'password_confirmation' => self::NOUVEAU])->assertRedirect(route('users.index'));
        $this->assertTrue((bool) User::where('email', 'nouveau@ex.test')->value('force_password_change'));
    }

    public function test_aucune_ecriture_partielle_en_cas_de_refus(): void
    {
        $admin = $this->compte('Admin');
        $agence = Agence::factory()->create();
        $autreAgence = Agence::factory()->create();
        $departement = Departement::factory()->create(['agence_id' => $agence->id]);
        $cible = $this->compte(['Demandeur', 'Gestionnaire'], ['agence_id' => $agence->id, 'departement_id' => $departement->id]);
        $avant = $this->empreinte($cible);

        // Confirmation différente : informations, rôles et rattachement NON enregistrés.
        $this->actingAs($admin)->from('/x')->put(route('users.update', $cible), $this->formulaire($cible, ['name' => 'Partiel',
            'roles' => ['Demandeur'], 'changer_mot_de_passe' => 1, 'password' => self::NOUVEAU, 'password_confirmation' => 'Different#Motdp1']))
            ->assertSessionHasErrors('password');
        $this->assertSame($avant, $this->empreinte($cible));

        // Rattachement incohérent : rien d'enregistré.
        $this->actingAs($admin)->from('/x')->put(route('users.update', $cible), $this->formulaire($cible, ['name' => 'Partiel',
            'agence_id' => $autreAgence->id, 'roles' => ['Demandeur']]))->assertSessionHasErrors('departement_id');
        $this->assertSame($avant, $this->empreinte($cible));

        // Refus d'organisation dans la transaction (entité déjà pourvue de deux supérieurs) : retour arrière complet.
        foreach ([1, 2] as $i) {
            $this->compte(['Demandeur', 'Superieur'], ['agence_id' => $agence->id, 'departement_id' => $departement->id, 'superieur' => 1]);
        }
        $this->actingAs($admin)->from('/x')->put(route('users.update', $cible), $this->formulaire($cible, ['name' => 'Partiel',
            'roles' => ['Demandeur'], 'superieur' => 1, 'changer_mot_de_passe' => 1, 'password' => self::NOUVEAU, 'password_confirmation' => self::NOUVEAU]))
            ->assertSessionHas('error');
        $this->assertSame($avant, $this->empreinte($cible));
    }

    /* ------------------------------------------------------------------
     | C8 : rôles et section des habilitations
     * ------------------------------------------------------------------ */

    public function test_roles_conserves_si_le_champ_roles_est_absent(): void
    {
        $admin = $this->compte('Admin');
        $agence = Agence::factory()->create();
        $cible = $this->compte(['Demandeur', 'Gestionnaire', 'Superieur'], ['agence_id' => $agence->id, 'superieur' => 1]);
        // Lot K (A-24) : un second Gestionnaire actif ; sinon la garde du dernier
        // titulaire refuserait l'opération, qui n'est pas l'objet de ce test.
        $this->compte('Gestionnaire');

        // Sans la section des habilitations : rôles et fonction de supérieur conservés.
        $this->actingAs($admin)->put(route('users.update', $cible), $this->formulaire($cible, ['name' => 'Sans roles']))
            ->assertRedirect(route('users.index'));
        $this->assertSame(['Demandeur', 'Gestionnaire', 'Superieur'], $cible->fresh()->getRoleNames()->sort()->values()->all());
        $this->assertTrue((bool) $cible->fresh()->superieur);

        // Section transmise, aucune case cochée : rôles retirés (sauf Superieur, géré par la case), fonction retirée.
        $this->actingAs($admin)->put(route('users.update', $cible), $this->formulaire($cible, ['habilitations_envoyees' => 1]))
            ->assertRedirect(route('users.index'));
        $this->assertSame([], $cible->fresh()->getRoleNames()->all());
        $this->assertFalse((bool) $cible->fresh()->superieur);
    }

    public function test_section_des_habilitations_selon_la_permission_et_non_le_nom_du_role(): void
    {
        $cible = $this->compte('Demandeur');
        $admin = $this->compte('Admin');
        $this->assertStringContainsString('name="roles[]"', $this->actingAs($admin)->get(route('users.edit', $cible))->getContent());

        // Un compte qui détient la permission sans être Admin ni SuperAdmin voit la section (même droit que le serveur).
        $delegue = $this->compte('Gestionnaire');
        $delegue->givePermissionTo('gerer-utilisateurs');
        $html = $this->actingAs($delegue)->get(route('users.edit', $cible))->assertOk()->getContent();
        $this->assertStringContainsString('name="roles[]"', $html);
        $this->assertStringContainsString('name="habilitations_envoyees"', $html);
    }

    public function test_protections_superadmin_et_permissions_conservees(): void
    {
        $admin = $this->compte('Admin');
        $superAdmin = $this->compte('SuperAdmin');
        $demandeur = $this->compte('Demandeur');
        $avant = $this->empreinte($superAdmin);

        // Un Admin n'agit pas sur un SuperAdmin, même sans toucher aux rôles.
        $this->actingAs($admin)->put(route('users.update', $superAdmin), $this->formulaire($superAdmin, ['name' => 'X']))->assertForbidden();
        $this->assertSame($avant, $this->empreinte($superAdmin));

        // Un Admin n'attribue pas le rôle SuperAdmin.
        $this->actingAs($admin)->put(route('users.update', $demandeur), $this->formulaire($demandeur, ['roles' => ['SuperAdmin']]))->assertForbidden();
        $this->assertFalse($demandeur->fresh()->hasRole('SuperAdmin'));

        // Sans gerer-utilisateurs : aucune modification d'un autre compte.
        $this->actingAs($demandeur)->put(route('users.update', $admin), $this->formulaire($admin, ['name' => 'X']))->assertForbidden();
        $this->assertNotSame('X', $admin->fresh()->name);
    }

    /* ------------------------------------------------------------------
     | U-7, C2 : rattachements
     * ------------------------------------------------------------------ */

    public function test_rattachement_coherent_agence_departement_service(): void
    {
        $admin = $this->compte('Admin');
        $a1 = Agence::factory()->create();
        $a2 = Agence::factory()->create();
        $d1 = Departement::factory()->create(['agence_id' => $a1->id]);
        $d2 = Departement::factory()->create(['agence_id' => $a2->id]);
        $s1 = Service::factory()->create(['departement_id' => $d1->id]);
        $s2 = Service::factory()->create(['departement_id' => $d2->id]);
        // Compte ancien sans rattachement : tout rattachement incohérent reste refusé.
        $cible = $this->compte('Demandeur', ['agence_id' => null]);

        $refus = [
            [['agence_id' => $a1->id, 'departement_id' => $d2->id, 'service_id' => null], 'departement_id'],
            [['agence_id' => $a1->id, 'departement_id' => $d1->id, 'service_id' => $s2->id], 'service_id'],
            [['agence_id' => $a1->id, 'departement_id' => null, 'service_id' => $s1->id], 'departement_id'],
            [['agence_id' => null, 'departement_id' => $d1->id, 'service_id' => null], 'agence_id'],
            [['agence_id' => 999999, 'departement_id' => null, 'service_id' => null], 'agence_id'],
            [['agence_id' => $a1->id, 'departement_id' => 999999, 'service_id' => null], 'departement_id'],
            [['agence_id' => 'abc', 'departement_id' => null, 'service_id' => null], 'agence_id'],
        ];
        foreach ($refus as [$r, $champ]) {
            $this->actingAs($admin)->from('/x')->put(route('users.update', $cible), $this->formulaire($cible, $r))->assertSessionHasErrors($champ);
            $this->actingAs($admin)->from('/x')->post(route('users.store'), $r + ['name' => 'N', 'prenom' => 'P', 'email' => Str::random(8).'@ex.test',
                'password' => self::NOUVEAU, 'password_confirmation' => self::NOUVEAU])->assertSessionHasErrors($champ);
        }
        $this->assertSame([null, null, null], [$cible->fresh()->agence_id, $cible->fresh()->departement_id, $cible->fresh()->service_id]);
        $this->assertSame(0, User::where('name', 'N')->count());

        $this->actingAs($admin)->put(route('users.update', $cible), $this->formulaire($cible, ['agence_id' => $a1->id, 'departement_id' => $d1->id, 'service_id' => $s1->id]))
            ->assertRedirect(route('users.index'));
        $this->assertSame([$a1->id, $d1->id, $s1->id], [(int) $cible->fresh()->agence_id, (int) $cible->fresh()->departement_id, (int) $cible->fresh()->service_id]);
    }

    public function test_rattachement_existant_ou_vide_conserve_quand_la_modification_ne_le_concerne_pas(): void
    {
        $admin = $this->compte('Admin');
        $agence = Agence::factory()->create();
        Departement::factory()->count(2)->create(['agence_id' => $agence->id]);
        Service::factory()->create();

        // Rattachement vide (agence seule) : la fiche propose une option vide, rien n'est présélectionné.
        $cible = $this->compte('Demandeur', ['agence_id' => $agence->id]);
        $html = $this->actingAs($admin)->get(route('users.edit', $cible))->assertOk()->getContent();
        preg_match('#<select id="departement_id".*?</select>#s', $html, $m);
        $this->assertStringContainsString('<option value=""></option>', $m[0]);
        $this->assertStringNotContainsString('selected', $m[0]);

        // Enregistrement des informations : le département et le service restent vides.
        $this->actingAs($admin)->put(route('users.update', $cible), $this->formulaire($cible, ['name' => 'Garde vide']))->assertRedirect(route('users.index'));
        $this->assertSame([$agence->id, null, null], [(int) $cible->fresh()->agence_id, $cible->fresh()->departement_id, $cible->fresh()->service_id]);

        // Champs non transmis : rattachement conservé.
        $this->actingAs($admin)->put(route('users.update', $cible), ['name' => 'Sans champs', 'prenom' => $cible->prenom, 'email' => $cible->email])
            ->assertRedirect(route('users.index'));
        $this->assertSame($agence->id, (int) $cible->fresh()->agence_id);

        // Rattachement ancien incohérent, non modifié : conservé tel quel (aucune réécriture silencieuse).
        $ailleurs = Departement::factory()->create();
        $ancien = $this->compte('Demandeur', ['agence_id' => $agence->id, 'departement_id' => $ailleurs->id]);
        $this->actingAs($admin)->put(route('users.update', $ancien), $this->formulaire($ancien, ['name' => 'Ancien']))->assertRedirect(route('users.index'));
        $this->assertSame(['Ancien', $ailleurs->id], [$ancien->fresh()->name, (int) $ancien->fresh()->departement_id]);
    }

    /* ------------------------------------------------------------------
     | U-5, C3 : Mon profil (l'e-mail reste réservé à l'administration)
     * ------------------------------------------------------------------ */

    public function test_mon_profil_ne_modifie_jamais_l_email(): void
    {
        $u = $this->compte('Demandeur');
        $adresse = $u->email;

        $this->actingAs($u)->patch(route('mon.profil.update'), ['name' => 'Nom profil', 'prenom' => $u->prenom, 'email' => 'autre@ex.test'])->assertSessionHasNoErrors();
        $this->actingAs($u)->patchJson(route('mon.profil.update'), ['name' => 'Nom profil', 'prenom' => $u->prenom, 'email' => 'json@ex.test']);

        $this->assertSame(['Nom profil', $adresse], [$u->fresh()->name, $u->fresh()->email]);
        $this->assertStringNotContainsString('name="email"', $this->actingAs($u)->get(route('profile.edit'))->assertOk()->getContent());
        $this->assertStringNotContainsString('name="email"', $this->actingAs($u)->get(route('mon.profil'))->assertOk()->getContent());
    }

    /* ------------------------------------------------------------------
     | U-6, C4 : réinitialisation par e-mail
     * ------------------------------------------------------------------ */

    public function test_demande_de_lien_reponse_neutre_et_lien_envoye_au_titulaire(): void
    {
        Notification::fake();
        $u = $this->compte('Demandeur');

        $existant = $this->from('/forgot-password')->post(route('password.email'), ['email' => $u->email]);
        $inconnu = $this->from('/forgot-password')->post(route('password.email'), ['email' => 'inconnu@ex.test']);

        foreach ([$existant, $inconnu] as $r) {
            $r->assertRedirect('/forgot-password')->assertSessionHasNoErrors()->assertSessionHas('status', PasswordResetLinkController::MESSAGE_NEUTRE);
        }
        Notification::assertSentTo($u, ResetPassword::class, function (ResetPassword $n) use ($u) {
            $mail = $n->toMail($u);
            $this->assertSame('GESTOK : réinitialisation de votre mot de passe', $mail->subject);
            $this->assertStringContainsString('/reset-password/'.$n->token, $mail->actionUrl);

            return true;
        });
        Notification::assertCount(1);
    }

    public function test_reinitialisation_politique_usage_unique_obligation_et_avertissement(): void
    {
        Notification::fake();
        $journal = [];
        Event::listen(MessageLogged::class, function (MessageLogged $e) use (&$journal) {
            $journal[] = $e->message.json_encode($e->context);
        });
        $u = $this->compte('Demandeur', ['force_password_change' => true]);
        $token = $this->jeton($u);

        // Mot de passe faible : refusé, lien toujours valable.
        $this->from('/r')->post(route('password.store'), ['token' => $token, 'email' => $u->email, 'password' => 'faible12', 'password_confirmation' => 'faible12'])
            ->assertSessionHasErrors('password');
        $this->assertTrue(Hash::check(self::ANCIEN, $u->fresh()->password));

        // Conforme : réinitialisé, obligation levée (mot de passe choisi par le titulaire), titulaire averti.
        $this->post(route('password.store'), ['token' => $token, 'email' => $u->email, 'password' => self::NOUVEAU, 'password_confirmation' => self::NOUVEAU])
            ->assertRedirect(route('login'))->assertSessionHas('status', NewPasswordController::MESSAGE_REINITIALISE);
        $this->assertTrue(Hash::check(self::NOUVEAU, $u->fresh()->password));
        $this->assertFalse((bool) $u->fresh()->force_password_change);
        Notification::assertSentTo($u, MotDePasseReinitialise::class);

        // Usage unique : le même lien est refusé ensuite.
        $this->from('/r')->post(route('password.store'), ['token' => $token, 'email' => $u->email, 'password' => 'Troisieme#Motdp1', 'password_confirmation' => 'Troisieme#Motdp1'])
            ->assertSessionHasErrors(['email' => NewPasswordController::MESSAGE_LIEN_INVALIDE]);
        $this->assertTrue(Hash::check(self::NOUVEAU, $u->fresh()->password));

        // Aucun mot de passe dans les journaux.
        foreach ($journal as $ligne) {
            foreach ([self::NOUVEAU, 'faible12', 'Troisieme#Motdp1'] as $secret) {
                $this->assertStringNotContainsString($secret, $ligne);
            }
        }
    }

    /**
     * Arbitrage du 19/12/2026 (option A) : après une réinitialisation réussie,
     * l'obligation de changer le mot de passe est levée et l'utilisateur se
     * connecte normalement ; un échec ne modifie pas le compte.
     */
    public function test_apres_reinitialisation_connexion_normale_et_echec_sans_effet(): void
    {
        Notification::fake();
        $u = $this->compte('Demandeur', ['force_password_change' => true]);
        $token = $this->jeton($u);
        $avant = $this->empreinte($u);

        // Échecs : confirmation différente, mot de passe faible, adresse d'un autre compte : compte inchangé.
        $autre = $this->compte('Demandeur');
        foreach ([
            ['password' => self::NOUVEAU, 'password_confirmation' => 'Different#Motdp1', 'email' => $u->email],
            ['password' => 'faible12', 'password_confirmation' => 'faible12', 'email' => $u->email],
            ['password' => self::NOUVEAU, 'password_confirmation' => self::NOUVEAU, 'email' => $autre->email],
        ] as $donnees) {
            $this->from('/r')->post(route('password.store'), ['token' => $token] + $donnees)->assertSessionHasErrors();
            $this->assertSame($avant, $this->empreinte($u));
        }
        $this->assertTrue(Hash::check(self::ANCIEN, $autre->fresh()->password));

        // Succès : obligation levée, puis connexion normale (accès direct, sans écran de changement imposé).
        $this->post(route('password.store'), ['token' => $token, 'email' => $u->email, 'password' => self::NOUVEAU, 'password_confirmation' => self::NOUVEAU])
            ->assertRedirect(route('login'));
        $this->assertFalse((bool) $u->fresh()->force_password_change);
        $this->post('/login', ['email' => $u->email, 'password' => self::NOUVEAU]);
        $this->assertAuthenticatedAs($u->fresh());
        $this->get(route('mes.demandes'))->assertOk();

        // Même règle que les autres changements choisis par le titulaire (profil, changement imposé, sa fiche).
        $this->assertFalse((bool) $u->fresh()->force_password_change);
    }

    public function test_pages_de_reinitialisation_en_francais_et_lien_sur_la_connexion(): void
    {
        $this->get('/login')->assertOk()->assertSee(route('password.request'), false)->assertSee('Mot de passe oublié ?');
        $this->get(route('password.request'))->assertOk()->assertSee('Mot de passe oublié')->assertSee('Recevoir le lien de réinitialisation')
            ->assertDontSee('Forgot your password');
        $this->get(route('password.reset', ['token' => 'jeton']))->assertOk()->assertSee('Choisir un nouveau mot de passe')
            ->assertSee('Enregistrer le nouveau mot de passe')->assertDontSee('Reset Password');

        // Confirmation affichée sur l'écran de connexion après une réinitialisation.
        $this->withSession(['status' => NewPasswordController::MESSAGE_REINITIALISE])->get('/login')->assertSee(NewPasswordController::MESSAGE_REINITIALISE);
    }

    public function test_lien_expire_refuse(): void
    {
        Notification::fake();
        $u = $this->compte('Demandeur');
        $token = $this->jeton($u);

        $this->travel((int) config('auth.passwords.users.expire') + 1)->minutes();
        $this->from('/r')->post(route('password.store'), ['token' => $token, 'email' => $u->email, 'password' => self::NOUVEAU, 'password_confirmation' => self::NOUVEAU])
            ->assertSessionHasErrors(['email' => NewPasswordController::MESSAGE_LIEN_INVALIDE]);
        $this->assertTrue(Hash::check(self::ANCIEN, $u->fresh()->password));
    }

    public function test_reinitialisation_ne_reactive_ni_un_compte_bloque_ni_un_compte_desactive(): void
    {
        Notification::fake();
        $bloque = $this->compte('Demandeur', ['bloque' => true]);
        $desactive = $this->compte('Demandeur', ['desactive_le' => now()]);

        foreach ([$bloque, $desactive] as $u) {
            $token = $this->jeton($u);
            $this->post(route('password.store'), ['token' => $token, 'email' => $u->email, 'password' => self::NOUVEAU, 'password_confirmation' => self::NOUVEAU])
                ->assertRedirect(route('login'));
            $this->assertSame([(bool) $u->bloque, $u->desactive_le?->toDateTimeString()],
                [(bool) $u->fresh()->bloque, $u->fresh()->desactive_le?->toDateTimeString()]);
            // Connexion toujours refusée.
            $this->post('/login', ['email' => $u->email, 'password' => self::NOUVEAU]);
            $this->assertGuest();
        }
    }

    public function test_demandes_de_lien_limitees(): void
    {
        Notification::fake();
        for ($i = 0; $i < 6; $i++) {
            $this->post(route('password.email'), ['email' => "x{$i}@ex.test"])->assertStatus(302);
        }
        $this->post(route('password.email'), ['email' => 'x7@ex.test'])->assertStatus(429);
    }

    private function jeton(User $u): string
    {
        $this->post(route('password.email'), ['email' => $u->email]);
        $token = null;
        Notification::assertSentTo($u, ResetPassword::class, function (ResetPassword $n) use (&$token) {
            $token = $n->token;

            return true;
        });

        return $token;
    }

    /* ------------------------------------------------------------------
     | U-8, C5 : suppression physique
     * ------------------------------------------------------------------ */

    public function test_toute_cle_etrangere_vers_users_est_une_trace_couverte(): void
    {
        $base = DB::connection()->getDatabaseName();
        $references = collect(DB::select('SELECT TABLE_NAME AS t, COLUMN_NAME AS c FROM information_schema.KEY_COLUMN_USAGE
            WHERE TABLE_SCHEMA = ? AND REFERENCED_TABLE_NAME = ?', [$base, 'users']))
            ->map(fn ($r) => $r->t.'.'.$r->c)->sort()->values()->all();
        $couvertes = collect(UserPolicy::REFERENCES_HISTORIQUES)->flatMap(fn ($cols, $t) => array_map(fn ($c) => "$t.$c", $cols))->sort()->values()->all();

        $this->assertNotEmpty($references);
        $this->assertSame([], array_values(array_diff($references, $couvertes)), 'Clé étrangère vers users non couverte par porteUnHistorique.');
    }

    public function test_suppression_physique_seulement_sans_aucune_trace(): void
    {
        $admin = $this->compte('Admin');

        // Aucune trace : suppression physique.
        $vierge = $this->compte('Demandeur');
        $this->actingAs($admin)->delete(route('users.destroy', $vierge))->assertRedirect(route('users.index'));
        $this->assertNull(User::find($vierge->id));

        // Inventaire créé : désactivé, la trace conserve son auteur.
        $controleur = $this->compte('ControleurStock');
        $inventaire = DB::table('inventaires')->insertGetId(['ulid' => (string) Str::ulid(), 'reference' => 'INV-U-1', 'type' => 'PARTIEL',
            'date_debut' => now()->toDateString(), 'date_fin' => now()->toDateString(), 'statut' => 'BROUILLON', 'cree_par' => $controleur->id,
            'created_at' => now(), 'updated_at' => now()]);
        $this->actingAs($admin)->delete(route('users.destroy', $controleur))->assertSessionHas('success');
        $this->assertNotNull($controleur->fresh()?->desactive_le);
        $this->assertSame($controleur->id, (int) DB::table('inventaires')->where('id', $inventaire)->value('cree_par'));

        // Compte créé par le formulaire (rôle Demandeur tracé dans l'historique des rôles) : désactivé, jamais supprimé.
        $this->actingAs($admin)->post(route('users.store'), ['agence_id' => Agence::factory()->create()->id, 'name' => 'Trace', 'prenom' => 'P', 'email' => 'trace@ex.test',
            'password' => self::NOUVEAU, 'password_confirmation' => self::NOUVEAU]);
        $trace = User::where('email', 'trace@ex.test')->firstOrFail();
        $this->actingAs($admin)->delete(route('users.destroy', $trace));
        $this->assertNotNull($trace->fresh()?->desactive_le);
        $this->assertTrue(DB::table('historique_roles')->where('user_id', $trace->id)->exists());

        // Auteur d'une trace seulement (journal des rôles) : désactivé.
        $auteur = $this->compte('Admin');
        DB::table('historique_roles')->insert(['user_id' => $controleur->id, 'utilisateur' => 'Contrôleur', 'role' => 'Demandeur', 'action' => 'attribue',
            'origine' => 'formulaire', 'effectue_par' => $auteur->id, 'created_at' => now(), 'updated_at' => now()]);
        $this->actingAs($admin)->delete(route('users.destroy', $auteur));
        $this->assertNotNull($auteur->fresh()?->desactive_le);
    }
}

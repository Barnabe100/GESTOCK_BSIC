<?php

namespace Tests\Feature\Lot1;

use App\Comptes\SecretInvalide;
use App\Comptes\SecretsInitiaux;
use App\Models\Agence;
use App\Models\Departement;
use App\Models\Service;
use App\Models\User;
use Database\Seeders\RolesAndPermissionsSeeder;
use Database\Seeders\UserSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

/**
 * Décision C (01/12/2026) : GESTOK_MOT_DE_PASSE_INITIAL et
 * GESTOK_SEED_MOT_DE_PASSE, deux fonctions et deux secrets distincts,
 * contrôlés au moment de l'usage (présence, robustesse, non-réutilisation),
 * sans jamais exposer leur valeur. Valeurs fictives propres aux tests.
 */
class SecretsInitiauxTest extends TestCase
{
    use RefreshDatabase;

    private const INITIAL = 'Provisoire#Essai2026';

    private const SEED = 'Installation#Essai2026';

    /** @var list<string> messages journalisés pendant le test */
    private array $journal = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesAndPermissionsSeeder::class);
        config(['gestok.mot_de_passe_initial' => self::INITIAL, 'gestok.seed_mot_de_passe' => self::SEED]);
        Event::listen(MessageLogged::class, fn (MessageLogged $e) => $this->journal[] = $e->message.' '.json_encode($e->context));
    }

    private function erreur(string $variable): ?string
    {
        try {
            SecretsInitiaux::verifier($variable);

            return null;
        } catch (SecretInvalide $e) {
            return $e->getMessage();
        }
    }

    private function importer(): \Illuminate\Testing\TestResponse
    {
        $admin = User::factory()->create();
        $admin->assignRole('Admin');
        $agence = Agence::factory()->create();
        $csv = "name,prenom,email,agence_id,departement_id,service_id,superieur,roles\nDIALLO,Awa,awa.secret@example.com,{$agence->id},,,0,\n";

        return $this->actingAs($admin)->from('/users-import')
            ->post('/users-import', ['file' => UploadedFile::fake()->createWithContent('utilisateurs.csv', $csv)]);
    }

    private function referentielInstallation(): void
    {
        Agence::factory()->create(['id' => 1]);
        Departement::factory()->create(['id' => 1, 'agence_id' => 1]);
        Service::factory()->create(['id' => 1, 'departement_id' => 1]);
    }

    private function aucuneFuite(string ...$textes): void
    {
        foreach (array_merge($this->journal, $textes) as $texte) {
            $this->assertStringNotContainsString(self::INITIAL, $texte);
            $this->assertStringNotContainsString(self::SEED, $texte);
        }
    }

    // ---------------- Contrôle des deux variables ----------------

    public function test_variables_absentes_ou_vides_refusees_avec_un_message_explicite(): void
    {
        foreach ([null, '', '   '] as $valeur) {
            config(['gestok.mot_de_passe_initial' => $valeur, 'gestok.seed_mot_de_passe' => $valeur]);
            $this->assertSame("GESTOK_MOT_DE_PASSE_INITIAL n'est pas configuré dans le fichier .env du serveur.", $this->erreur(SecretsInitiaux::INITIAL));
            $this->assertSame("GESTOK_SEED_MOT_DE_PASSE n'est pas configuré dans le fichier .env du serveur.", $this->erreur(SecretsInitiaux::SEED));
        }
    }

    public function test_secrets_distincts_acceptes_secrets_identiques_refuses(): void
    {
        $this->assertSame(self::INITIAL, SecretsInitiaux::motDePasseInitial());
        $this->assertSame(self::SEED, SecretsInitiaux::motDePasseSeed());

        config(['gestok.seed_mot_de_passe' => self::INITIAL]);
        $message = 'GESTOK_MOT_DE_PASSE_INITIAL et GESTOK_SEED_MOT_DE_PASSE doivent être deux secrets distincts.';
        $this->assertSame($message, $this->erreur(SecretsInitiaux::INITIAL));
        $this->assertSame($message, $this->erreur(SecretsInitiaux::SEED));

        // Une seule fonction utilisée : l'autre variable peut rester vide (aucune valeur de secours).
        config(['gestok.seed_mot_de_passe' => '']);
        $this->assertSame(self::INITIAL, SecretsInitiaux::motDePasseInitial());
        $this->assertNotNull($this->erreur(SecretsInitiaux::SEED), 'jamais remplacée par l\'autre variable');
    }

    public function test_secret_trop_court_ou_insuffisamment_robuste_refuse_sans_afficher_sa_valeur(): void
    {
        foreach (['Court#1a', 'sansmajuscule#2026', 'SANSMINUSCULE#2026', 'SansChiffre#Abcdef', 'SansSpecial2026Abc', 'Password#2026Abc', 'Gestok#2026Secret', 'Azerty#2026Secret'] as $faible) {
            config(['gestok.mot_de_passe_initial' => $faible]);
            $message = $this->erreur(SecretsInitiaux::INITIAL);
            $this->assertNotNull($message, $faible);
            $this->assertStringStartsWith('GESTOK_MOT_DE_PASSE_INITIAL est trop faible', $message);
            $this->assertStringNotContainsString($faible, $message);
        }
    }

    // ---------------- Import ----------------

    public function test_import_avec_configuration_valide_hache_et_impose_le_changement(): void
    {
        $reponse = $this->importer()->assertSessionHas('success');
        $u = User::where('email', 'awa.secret@example.com')->firstOrFail();

        $this->assertNotSame(self::INITIAL, $u->password);
        $this->assertTrue(Hash::check(self::INITIAL, $u->password));
        $this->assertTrue((bool) $u->force_password_change);
        $this->aucuneFuite($reponse->getContent(), json_encode(session()->all()));
    }

    public function test_import_avec_configuration_invalide_refuse_sans_creation(): void
    {
        foreach (['faible' => 'Court#1a', 'identique' => self::SEED] as $cas => $valeur) {
            config(['gestok.mot_de_passe_initial' => $valeur]);
            $reponse = $this->importer()->assertRedirect('/users-import');
            $this->assertStringStartsWith('Import annulé : GESTOK_', session('error'), $cas);
            $this->assertStringNotContainsString($valeur, session('error'), $cas);
            $this->assertDatabaseMissing('users', ['email' => 'awa.secret@example.com']);
        }
        $this->aucuneFuite();
    }

    // ---------------- Seeder privilégié ----------------

    public function test_seeder_avec_configuration_valide_puis_rejouable(): void
    {
        $this->referentielInstallation();
        $this->seed(UserSeeder::class);
        $this->seed(UserSeeder::class);

        foreach (['superadmin@test.com' => 'SuperAdmin', 'admin@test.com' => 'Admin'] as $email => $role) {
            $this->assertSame(1, User::where('email', $email)->count());
            $u = User::where('email', $email)->first();
            $this->assertTrue($u->hasRole($role));
            $this->assertTrue(Hash::check(self::SEED, $u->password));
            $this->assertTrue((bool) $u->force_password_change);
        }
        $this->aucuneFuite();
    }

    public function test_seeder_avec_configuration_invalide_ne_cree_aucun_compte(): void
    {
        $this->referentielInstallation();

        foreach (['vide' => '', 'faible' => 'Court#1a', 'identique' => self::INITIAL] as $cas => $valeur) {
            config(['gestok.seed_mot_de_passe' => $valeur]);
            try {
                $this->seed(UserSeeder::class);
                $this->fail("Seeder accepté ($cas)");
            } catch (SecretInvalide $e) {
                if ($valeur !== '') {
                    $this->assertStringNotContainsString($valeur, $e->getMessage(), $cas);
                }
            }
            $this->assertSame(0, User::whereIn('email', ['superadmin@test.com', 'admin@test.com'])->count(), $cas);
        }
    }

    public function test_seeder_ne_reinitialise_ni_ne_reactive_ni_ne_modifie_un_compte_existant(): void
    {
        $this->referentielInstallation();
        $existant = User::factory()->create(['email' => 'superadmin@test.com', 'password' => Hash::make('Personnel#Choisi2026'),
            'force_password_change' => false, 'desactive_le' => now(), 'bloque' => 1]);
        $existant->assignRole('Demandeur'); // rôle SuperAdmin retiré par l'administration

        $this->seed(UserSeeder::class);

        $existant->refresh();
        $this->assertTrue(Hash::check('Personnel#Choisi2026', $existant->password), 'mot de passe inchangé');
        $this->assertFalse((bool) $existant->force_password_change);
        $this->assertNotNull($existant->desactive_le, 'pas de réactivation');
        $this->assertTrue((bool) $existant->bloque, 'pas de déblocage');
        $this->assertSame(['Demandeur'], $existant->getRoleNames()->all(), 'rôles inchangés');
        $this->assertSame(1, User::where('email', 'superadmin@test.com')->count(), 'aucun doublon');
        $this->assertTrue(User::where('email', 'admin@test.com')->first()->hasRole('Admin'), 'le compte manquant est créé');
    }

    // ---------------- Rotation des mots de passe exposés ----------------

    public function test_rotation_refusee_si_le_secret_initial_est_faible_ou_reutilise(): void
    {
        foreach (['Court#1a', self::SEED] as $valeur) {
            config(['gestok.mot_de_passe_initial' => $valeur]);
            $this->artisan('gestok:mots-de-passe-exposes', ['--appliquer' => true])
                ->expectsQuestion('Valeur exposée n°1 (laisser vide pour terminer)', 'Ancien#ExposeQ7')
                ->expectsQuestion('Valeur exposée n°2 (laisser vide pour terminer)', '')
                ->doesntExpectOutputToContain($valeur)
                ->assertFailed();
        }
    }

    // ---------------- Dépôt ----------------

    public function test_env_example_ne_contient_aucune_valeur(): void
    {
        $contenu = file_get_contents(base_path('.env.example'));
        $this->assertMatchesRegularExpression('/^GESTOK_MOT_DE_PASSE_INITIAL=\s*$/m', $contenu);
        $this->assertMatchesRegularExpression('/^GESTOK_SEED_MOT_DE_PASSE=\s*$/m', $contenu);
    }
}

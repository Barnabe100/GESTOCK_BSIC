<?php

namespace Database\Seeders;

use Illuminate\Database\Console\Seeds\WithoutModelEvents;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Hash;
use \App\Models\User;
use App\Comptes\SecretsInitiaux;
use Illuminate\Support\Facades\Log;



class UserSeeder extends Seeder
{
    /**
     * Run the database seeds.
     */
    public function run(): void
    {
        // Lot 1, L1-5 et décision C (01/12/2026) : le mot de passe des comptes
        // d'installation est lu dans la configuration du serveur
        // (GESTOK_SEED_MOT_DE_PASSE), jamais dans le code, et contrôlé avant
        // toute création : présent, robuste, distinct de
        // GESTOK_MOT_DE_PASSE_INITIAL. Le message d'erreur ne contient jamais
        // la valeur. Changement obligatoire à la première connexion.
        //
        // Production : db:seed exige une confirmation explicite ou --force
        // (Laravel) ; voir docs/INSTALLATION_SECRETS.md.
        $motDePasse = SecretsInitiaux::motDePasseSeed();

        $comptes = [
            'superadmin@test.com' => [['name' => 'TEBDA', 'prenom' => 'Barnabé'], ['SuperAdmin', 'Demandeur']], // E11 : Demandeur par défaut
            'admin@test.com' => [['name' => 'ADMIN', 'prenom' => 'Système'], ['Admin', 'Demandeur']],           // E11 : Demandeur par défaut
        ];

        foreach ($comptes as $email => [$identite, $roles]) {
            // Recherche sur l'e-mail uniquement : ni doublon, ni modification
            // d'un compte existant (mot de passe, rôles, désactivation ou
            // blocage inchangés). Les rôles ne sont attribués qu'à la création.
            $compte = User::firstOrCreate(['email' => $email], $identite + [
                'password' => Hash::make($motDePasse),
                'force_password_change' => true,
                'agence_id' => 1,
                'departement_id' => 1,
                'service_id' => 1,
                'superieur' => 0,
            ]);

            if ($compte->wasRecentlyCreated) {
                $compte->assignRole($roles);
                Log::info('UserSeeder : compte d\'installation créé', ['email' => $email]);
            } else {
                Log::info('UserSeeder : compte d\'installation existant, laissé inchangé', ['email' => $email]);
            }
        }

        /*User::firstOrCreate([
            'name' => 'GESTIONNAIRE',
            'prenom' => 'Stock',
            'email' => 'gestionnaire@test.com',
            'password' => Hash::make($motDePasse),
            'agence_id' => 1,
            'departement_id' => 1,
            'service_id' => 1,
            'superieur' => 0,
        ])->assignRole('Gestionnaire');

        User::firstOrCreate([
            'name' => 'Departement',
            'prenom' => 'Superieur',
            'email' => 'supdep@test.com',
            'password' => Hash::make($motDePasse),
            'agence_id' => 1,
            'departement_id' => 1,
            'service_id' => 1,
            'superieur' => 0,
        ])->assignRole('Superieur');

        User::firstOrCreate([
            'name' => 'Agence',
            'prenom' => 'Superieur',
            'email' => 'supag@test.com',
            'password' => Hash::make($motDePasse),
            'agence_id' => 1,
            'departement_id' => 1,
            'service_id' => 1,
            'superieur' => 0,
        ])->assignRole('Superieur');

        User::firstOrCreate([
            'name' => 'Agence',
            'prenom' => 'Demandeur',
            'email' => 'demag@test.com',
            'password' => Hash::make($motDePasse),
            'agence_id' => 1,
            'departement_id' => 1,
            'service_id' => 1,
            'superieur' => 0,
        ])->assignRole('Superieur');

        User::firstOrCreate([
            'name' => 'Departement',
            'prenom' => 'Demandeur',
            'email' => 'demdep@test.com',
            'password' => Hash::make($motDePasse),
            'agence_id' => 1,
            'departement_id' => 1,
            'service_id' => 1,
            'superieur' => 0,
        ])->assignRole('Superieur');

        User::firstOrCreate([
            'name' => 'Finale',
            'prenom' => 'Validateur',
            'email' => 'valfinal@test.com',
            'password' => Hash::make($motDePasse),
            'agence_id' => 1,
            'departement_id' => 1,
            'service_id' => 1,
            'superieur' => 0,
        ])->assignRole('ValidateurDemande');

        User::firstOrCreate([
            'name' => 'Commande',
            'prenom' => 'Validateur',
            'email' => 'valcom@test.com',
            'password' => Hash::make($motDePasse),
            'agence_id' => 1,
            'departement_id' => 1,
            'service_id' => 1,
            'superieur' => 0,
        ])->assignRole('ValidateurCommande'); */
    }
}

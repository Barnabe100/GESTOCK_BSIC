<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Spatie\Permission\Models\Role;
use Spatie\Permission\Models\Permission;

class RolesAndPermissionsSeeder extends Seeder
{
    /** Module Inventaire : permissions réservées aux rôles dédiés. */
    /** Module de sauvegarde : permissions réservées à ses rôles (migration 2026_12_21_000002). */
    public const PERMISSIONS_SAUVEGARDE = ['acces-sauvegardes', 'exploitation-sauvegardes', 'approbation-restaurations'];

    public const PERMISSIONS_INVENTAIRE = ['gerer-inventaires', 'valider-inventaires'];

    public function run()
    {
        /*
        |--------------------------------------------------------------------------
        | RESET CACHE
        |--------------------------------------------------------------------------
        */

        app()[\Spatie\Permission\PermissionRegistrar::class]
            ->forgetCachedPermissions();

        /*
        |--------------------------------------------------------------------------
        | PERMISSIONS
        |--------------------------------------------------------------------------
        */

        $permissions = [

            // DEMANDES
            'creer-demande',
            'modifier-demande',
            'supprimer-demande',
            'lister-demande',
            'valider-demande',

            // COMMANDES
            'creer-commande',
            'modifier-commande',
            'supprimer-commande',
            'lister-commande',
            'gerer-commande',
            'valider-commande',
            'livrer-commande',

            // STOCK
            'gerer-stock',
            // R-03 : correction exceptionnelle du coût du stock initial (SuperAdmin uniquement)
            'corriger-cout-stock-initial',

            // UTILISATEURS
            'gerer-utilisateurs',

            // JOURNAL D'AUDIT : permission du seul rôle JournalAudit
            'consulter-journal-audit',

            // ETATS
            'voir-etats',
            'exporter-etats',

            // SERVICES
            'gerer-service',

            // DEPARTEMENTS
            'gerer-departement',

            // AGENCES
            'gerer-agence',

            // TYPE ARTICLE
            'gerer-type-article',
            // CONSULTATION (rôle Consultant) : noms dédiés, jamais identiques à
            // une capacité d'opération ni à une méthode de Policy
            'consulter-commandes-receptionnees',
            'consulter-etats',
            'consulter-mouvements',

            // INVENTAIRE : rôles dédiés, attribués explicitement (jamais au
            // SuperAdmin par défaut ; capacités « rôle ET permission »)
            ...self::PERMISSIONS_INVENTAIRE,
        ];

        foreach ($permissions as $permission) {

            Permission::firstOrCreate([
                'name' => $permission
            ]);
        }

        /*
        |--------------------------------------------------------------------------
        | ROLES
        |--------------------------------------------------------------------------
        */

        $superAdmin = Role::firstOrCreate([
            'name' => 'SuperAdmin'
        ]);

        $admin = Role::firstOrCreate([
            'name' => 'Admin'
        ]);
        $gestionnaire = Role::firstOrCreate([
            'name' => 'Gestionnaire'
        ]);

        $demandeur = Role::firstOrCreate([
            'name' => 'Demandeur'
        ]);

        $validateurD = Role::firstOrCreate([
            'name' => 'ValidateurDemande'
        ]);

        $validateurC = Role::firstOrCreate([
            'name' => 'ValidateurCommande'
        ]);

        // N-13 : variable distincte (l'ancienne réutilisation de $validateurC
        // donnait valider-commande au Superieur au lieu du ValidateurCommande).
        $superieur = Role::firstOrCreate([
            'name' => 'Superieur'
        ]);
        // Consultation sans opération (décision validée)
        $consultant = Role::firstOrCreate([
            'name' => 'Consultant'
        ]);
        // Module Inventaire (rôles cumulables, attribution explicite)
        $controleurStock = Role::firstOrCreate([
            'name' => 'ControleurStock'
        ]);
        $validateurInventaire = Role::firstOrCreate([
            'name' => 'ValidateurInventaire'
        ]);
        // Journal d'audit : rôle dédié, attribué explicitement (jamais par
        // défaut, ni à l'Admin ni au SuperAdmin).
        $journalAudit = Role::firstOrCreate([
            'name' => 'JournalAudit'
        ]);



        /*
        |--------------------------------------------------------------------------
        | AFFECTATION PERMISSIONS
        |--------------------------------------------------------------------------
        */

        // JOURNAL D'AUDIT : permission réservée au rôle JournalAudit (retirée
        // de tout autre rôle si une version précédente l'avait accordée).
        Permission::findByName('consulter-journal-audit', 'web')->roles()->sync([$journalAudit->id]);

        // 🔥 SUPER ADMIN
        // Module Inventaire : les permissions d'inventaire ne sont pas
        // accordées automatiquement au SuperAdmin (attribution explicite).
        // Journal d'audit : la permission n'est pas accordée au SuperAdmin
        // (rôle JournalAudit requis). Sauvegardes : idem (rôles
        // ExploitantSauvegarde et ApprobateurRestauration requis).
        $superAdmin->givePermissionTo(
            Permission::whereNotIn('name', [...self::PERMISSIONS_INVENTAIRE, 'consulter-journal-audit', ...self::PERMISSIONS_SAUVEGARDE])->get()
        );



        // 🔥 ADMIN
        $admin->givePermissionTo([
            'gerer-service',
            'gerer-departement',
            'gerer-agence',
            'gerer-utilisateurs',
        ]);
        //GESTIONNAIRE
        $gestionnaire->givePermissionTo([
            'gerer-stock',
            'voir-etats',
            'exporter-etats',


            'creer-commande',
            'modifier-commande',
            'livrer-commande',
            'lister-commande',
            'gerer-type-article',
        ]);

        // 🔥 DEMANDEUR
        $demandeur->givePermissionTo([
            'creer-demande',
            'modifier-demande',
            'lister-demande',
        ]);



        // 🔥 MAGASINIER
        $validateurD->givePermissionTo([

            'valider-demande',
        ]);

        // 🔥 ACHETEUR : validation des commandes (rôle ET permission exigés)
        $validateurC->givePermissionTo([
            'valider-commande',
        ]);
        // Superieur : aucune permission de module (validation des demandes par
        // désignation, DesignationSuperieur).
        // 🔥 CONSULTANT : lecture seule
        $consultant->givePermissionTo([
            'consulter-commandes-receptionnees',
            'consulter-etats',
            'consulter-mouvements',
        ]);

        // INVENTAIRE
        $controleurStock->givePermissionTo(['gerer-inventaires']);
        $validateurInventaire->givePermissionTo(['valider-inventaires']);
    }
}

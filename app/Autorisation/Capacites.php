<?php

namespace App\Autorisation;

use App\Models\User;

/**
 * Socle des droits côté serveur : définition UNIQUE des capacités de GESTOK.
 *
 * Chaque capacité reproduit exactement les conditions d'accès DÉJÀ présentes
 * dans l'application (menu latéral, boutons, seeder des rôles et des
 * permissions). Aucune règle n'est inventée :
 * - « permissions » : permission Spatie déjà utilisée par l'interface (@can)
 *   ou déjà attribuée par RolesAndPermissionsSeeder ;
 * - « roles » : rôles auxquels l'interface propose déjà la fonctionnalité.
 * Quand l'interface et le seeder divergent, l'UNION est retenue à titre
 * provisoire, pour ne bloquer aucun usage légitime existant, et la divergence
 * est documentée (MATRICE_ROLES_PERMISSIONS_GESTOK.md) dans l'attente de la
 * décision Q1.
 *
 * Les capacités sont enregistrées comme Gates (AuthServiceProvider) et
 * appliquées sur les routes par le middleware « can: ».
 */
final class Capacites
{
    /**
     * Permissions de CONSULTATION (rôle Consultant). Leurs noms ne doivent
     * jamais être ceux d'une capacité d'opération ni d'une méthode de Policy :
     * Spatie (register_permission_check_method) accorderait sinon l'ability
     * du même nom. Contrôlé par ConsultantSocleTest.
     */
    public const PERMISSIONS_CONSULTATION = [
        'consulter-commandes-receptionnees',
        'consulter-etats',
        'consulter-mouvements',
    ];

    /** Capacités de simple lecture (aucune écriture possible par elles). */
    public const CAPACITES_LECTURE = [
        'voir-commandes',
        'voir-etats',
        'voir-mouvements',
        'consulter-commandes-receptionnees',
        'consulter-toutes-demandes',
        'consulter-etats',
        'consulter-mouvements',
        'voir-tableau-de-bord-global',
        'voir-tableau-de-bord-consultation',
        'voir-montant-commandes',
        'consulter-inventaires-valides',
        'consulter-sauvegardes',
    ];

    public const DEFINITIONS = [
        // Gestion des comptes : @can('gerer-utilisateurs') (menu, Admin et SuperAdmin)
        'gerer-utilisateurs' => ['permissions' => ['gerer-utilisateurs'], 'roles' => []],

        // Organisation : @can('gerer-agence'|'gerer-departement'|'gerer-service') (menu)
        'gerer-agence' => ['permissions' => ['gerer-agence'], 'roles' => []],
        'gerer-departement' => ['permissions' => ['gerer-departement'], 'roles' => []],
        'gerer-service' => ['permissions' => ['gerer-service'], 'roles' => []],

        // Articles, catégories, types d'articles, rebut : @can('gerer-stock') (menu)
        'gerer-stock' => ['permissions' => ['gerer-stock'], 'roles' => []],

        // Mouvements de stock : menu @role('Gestionnaire') ; module de stock (gerer-stock)
        // A3 : consultation de tous les mouvements, aussi par le Consultant
        // (permission dédiée consulter-mouvements, distincte de gerer-stock :
        // aucune mise au rebut ni modification du stock).
        'voir-mouvements' => ['permissions' => ['gerer-stock', 'consulter-mouvements'], 'roles' => ['Gestionnaire']],
        'consulter-mouvements' => ['permissions' => ['consulter-mouvements'], 'roles' => []],

        // Fournisseurs : menu hasAnyRole(['SuperAdmin', 'Gestionnaire'])
        'gerer-fournisseurs' => ['permissions' => [], 'roles' => ['SuperAdmin', 'Gestionnaire']],

        // Lot JF (JF-1, décision validée) : paramétrage des jours fériés, Admin et SuperAdmin.
        'gerer-jours-feries' => ['permissions' => [], 'roles' => ['Admin', 'SuperAdmin']],

        // Lecture du module Commandes (liste, fiche) : rôles du module, ou
        // Consultant (permission consulter-commandes-receptionnees : commandes
        // réceptionnées seulement, filtre appliqué par CommandeController).
        'voir-commandes' => ['permissions' => ['consulter-commandes-receptionnees'], 'roles' => ['ValidateurCommande', 'Gestionnaire', 'SuperAdmin']],
        'consulter-commandes-receptionnees' => ['permissions' => ['consulter-commandes-receptionnees'], 'roles' => []],
        // Commandes (module) : menu hasAnyRole(['ValidateurCommande', 'Gestionnaire', 'SuperAdmin'])
        'acceder-commandes' => ['permissions' => [], 'roles' => ['ValidateurCommande', 'Gestionnaire', 'SuperAdmin']],
        // Création, modification, lignes : @hasanyrole('Gestionnaire|SuperAdmin') (commandes/index, show)
        'preparer-commandes' => ['permissions' => [], 'roles' => ['Gestionnaire', 'SuperAdmin']],
        // Suppression (archivage) : @role('SuperAdmin') (commandes/index)
        'supprimer-commandes' => ['permissions' => [], 'roles' => ['SuperAdmin']],
        // Soumission : réservée au Gestionnaire (décision validée 3.6).
        'soumettre-commandes' => ['permissions' => [], 'roles' => ['Gestionnaire']],
        // Validation : rôle ValidateurCommande ou SuperAdmin ET permission
        // valider-commande (décision validée 3.6 ; seeder corrigé, N-13).
        // La règle « jamais la commande qu'on a soi-même soumise » est
        // appliquée par CommandeController::valider.
        'valider-commandes' => ['permissions' => ['valider-commande'], 'roles' => ['ValidateurCommande', 'SuperAdmin'], 'exige' => 'role_et_permission'],
        // Réception (A1, décision validée) : Gestionnaire SEULEMENT. Ni le
        // ValidateurCommande, ni le SuperAdmin, ni le Consultant. Aucune
        // permission n'ouvre cette capacité (la permission livrer-commande,
        // que le SuperAdmin détient, n'est plus prise en compte).
        'receptionner-commandes' => ['permissions' => [], 'roles' => ['Gestionnaire']],
        // Lot I (E-02, A-18 recommandé) : solde ou annulation d'une commande
        // validée, avec motif, par le Validateur commande (rôle ET permission
        // valider-commande). Jamais le Gestionnaire, qui réceptionne (A1), ni le
        // Consultant ; pas d'accès implicite du SuperAdmin.
        'cloturer-commandes' => ['permissions' => ['valider-commande'], 'roles' => ['ValidateurCommande'], 'exige' => 'role_et_permission'],

        // États et leurs exports : menu hasAnyRole(['Gestionnaire', 'ValidateurDemande']) ;
        // seeder : permission voir-etats (Gestionnaire, SuperAdmin). Union provisoire.
        // A2 : le Consultant consulte tous les rapports (permission dédiée
        // consulter-etats) ; les rapports sont en lecture seule.
        'voir-etats' => ['permissions' => ['voir-etats', 'consulter-etats'], 'roles' => ['Gestionnaire', 'ValidateurDemande']],
        'consulter-etats' => ['permissions' => ['consulter-etats'], 'roles' => []],

        // Exports des demandes : hasAnyRole(['SuperAdmin', 'Admin', 'Gestionnaire'])
        'exporter-demandes' => ['permissions' => [], 'roles' => ['SuperAdmin', 'Admin', 'Gestionnaire']],

        // Listes du circuit des demandes (menu)
        // Décision du 01/12/2026 : aussi le remplaçant temporaire en vigueur
        // (il occupe la place d'un titulaire pendant la période).
        'lister-demandes-superieur' => ['permissions' => [], 'roles' => ['Superieur'], 'remplacant_temporaire' => true],
        'lister-demandes-gestionnaire' => ['permissions' => [], 'roles' => ['Gestionnaire']],
        // Validation finale : menu @role('ValidateurDemande') ; permission valider-demande
        'lister-validation-finale' => ['permissions' => ['valider-demande'], 'roles' => ['ValidateurDemande']],

        // Traitement par le gestionnaire (quantités accordées, rejet, livraison) :
        // hasAnyRole(['Gestionnaire', 'SuperAdmin'])
        'traiter-demandes' => ['permissions' => [], 'roles' => ['Gestionnaire', 'SuperAdmin']],
        // Validation finale : menu @role('ValidateurDemande') ; permission valider-demande
        'valider-finale-demandes' => ['permissions' => ['valider-demande'], 'roles' => ['ValidateurDemande']],
        // N01 : consultation de TOUTES les demandes, réservée aux circuits qui
        // l'exigent : traitement et livraison (Gestionnaire), validation finale
        // (ValidateurDemande), administration (SuperAdmin). Le Supérieur n'en
        // bénéficie plus (son entité, ses demandes attribuées, ses intérims).
        'consulter-toutes-demandes' => ['permissions' => [], 'roles' => ['Gestionnaire', 'ValidateurDemande', 'SuperAdmin']],
        // E10, puis Q6 (décision validée, appliquée avec les tableaux de bord
        // dédiés) : le Supérieur et le ValidateurDemande sont retirés de
        // l'ancien tableau « global ». Depuis les tableaux de bord par profil
        // (App\TableauxDeBord\Espaces), cette capacité ne choisit plus le
        // tableau affiché ; elle est conservée pour la compatibilité.
        'voir-tableau-de-bord-global' => ['permissions' => [], 'roles' => ['Gestionnaire', 'SuperAdmin', 'Admin', 'ValidateurCommande']],
        // E10 : tableau de bord de consultation (Consultant), limité à ses droits.
        'voir-tableau-de-bord-consultation' => ['permissions' => ['consulter-commandes-receptionnees', 'consulter-etats', 'consulter-mouvements'], 'roles' => []],
        // Q5 (décision validée) : montant des commandes visible UNIQUEMENT par
        // le SuperAdmin, le Gestionnaire et le ValidateurCommande. Jamais par
        // l'Admin, le Supérieur, le Demandeur, le Consultant ni le
        // ValidateurDemande. Lecture seule.
        'voir-montant-commandes' => ['permissions' => [], 'roles' => ['SuperAdmin', 'Gestionnaire', 'ValidateurCommande']],
        // Archivage d'une demande : @role('SuperAdmin')
        'archiver-demandes' => ['permissions' => [], 'roles' => ['SuperAdmin']],
        // Lot L1 (A-29) : vue d'audit unifiée, en lecture seule. Domaines par
        // rôle dans App\Audit\JournalAudit.
        // Rôle JournalAudit (attribué explicitement) ET sa permission
        // consulter-journal-audit : aucun accès par défaut, aucun accès du seul
        // fait d'un rôle administratif (Admin, SuperAdmin) ni par attribution
        // individuelle d'une permission.
        'consulter-journal-audit' => ['permissions' => ['consulter-journal-audit'], 'roles' => ['JournalAudit'], 'exige' => 'role_et_permission'],

        // Module de sauvegarde (migration 2026_12_21_000002) : rôle ET
        // permission ; aucun accès du seul fait d'un rôle administratif
        // (SuperAdmin compris). Noms de capacités distincts des permissions.
        // L'exécution d'une restauration n'est pas une capacité web : elle est
        // faite par le processus technique (planificateur ou ligne de commande).
        'consulter-sauvegardes' => ['permissions' => ['acces-sauvegardes'], 'roles' => ['ExploitantSauvegarde', 'ApprobateurRestauration'], 'exige' => 'role_et_permission'],
        'creer-sauvegardes' => ['permissions' => ['exploitation-sauvegardes'], 'roles' => ['ExploitantSauvegarde'], 'exige' => 'role_et_permission'],
        'verifier-sauvegardes' => ['permissions' => ['exploitation-sauvegardes'], 'roles' => ['ExploitantSauvegarde'], 'exige' => 'role_et_permission'],
        'proteger-sauvegardes' => ['permissions' => ['exploitation-sauvegardes'], 'roles' => ['ExploitantSauvegarde'], 'exige' => 'role_et_permission'],
        'supprimer-sauvegardes' => ['permissions' => ['exploitation-sauvegardes'], 'roles' => ['ExploitantSauvegarde'], 'exige' => 'role_et_permission'],
        'gerer-politiques-sauvegarde' => ['permissions' => ['exploitation-sauvegardes'], 'roles' => ['ExploitantSauvegarde'], 'exige' => 'role_et_permission'],
        'demander-restauration' => ['permissions' => ['exploitation-sauvegardes'], 'roles' => ['ExploitantSauvegarde'], 'exige' => 'role_et_permission'],
        'approuver-restauration' => ['permissions' => ['approbation-restaurations'], 'roles' => ['ApprobateurRestauration'], 'exige' => 'role_et_permission'],

        // Module Inventaire. Noms de capacités distincts des permissions
        // (gerer-inventaires, valider-inventaires) : Spatie accorderait sinon
        // l'ability à tout détenteur de la permission, sans le rôle. Rôle ET
        // permission exigés ; aucun accès implicite du SuperAdmin.
        'controler-inventaires' => ['permissions' => ['gerer-inventaires'], 'roles' => ['ControleurStock'], 'exige' => 'role_et_permission'],
        'decider-inventaires' => ['permissions' => ['valider-inventaires'], 'roles' => ['ValidateurInventaire'], 'exige' => 'role_et_permission'],
        // Consultation des inventaires validés, en lecture seule.
        'consulter-inventaires-valides' => ['permissions' => [], 'roles' => ['Gestionnaire', 'Consultant']],
    ];

    public static function noms(): array
    {
        return array_keys(self::DEFINITIONS);
    }

    public static function autorise(?User $utilisateur, string $capacite): bool
    {
        if (! $utilisateur || ! isset(self::DEFINITIONS[$capacite])) {
            return false;
        }

        $definition = self::DEFINITIONS[$capacite];

        // Capacité qui exige à la fois l'un des rôles ET l'une des permissions.
        if (($definition['exige'] ?? null) === 'role_et_permission') {
            return $utilisateur->hasAnyRole($definition['roles'])
                && collect($definition['permissions'])->contains(
                    fn ($p) => $utilisateur->getAllPermissions()->contains('name', $p)
                );
        }

        if ($definition['roles'] !== [] && $utilisateur->hasAnyRole($definition['roles'])) {
            return true;
        }

        foreach ($definition['permissions'] as $permission) {
            // Une permission absente de la base ne doit pas lever d'exception.
            if ($utilisateur->getAllPermissions()->contains('name', $permission)) {
                return true;
            }
        }

        // Remplaçant temporaire en vigueur (période, entité et éligibilité
        // vérifiées à chaque requête ; droit perdu à la fin du remplacement).
        if (($definition['remplacant_temporaire'] ?? false) === true) {
            return \App\Services\GestionInterims::estRemplacantEnVigueur($utilisateur);
        }

        return false;
    }
}

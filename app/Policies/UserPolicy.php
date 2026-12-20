<?php

namespace App\Policies;

use App\Autorisation\Capacites;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\Models\Role;

/**
 * Droits sur les comptes utilisateurs (socle des droits serveur).
 *
 * - Gestion des comptes réservée à la capacité « gerer-utilisateurs »
 *   (permission déjà utilisée par le menu : Admin et SuperAdmin).
 * - Un utilisateur ne modifie jamais ses propres rôles, ne se bloque pas et ne
 *   se supprime pas lui-même ; il garde la modification de son mot de passe.
 * - Seul un SuperAdmin peut attribuer ou retirer le rôle SuperAdmin, ou agir
 *   sur un compte SuperAdmin. Le dernier SuperAdmin ne peut pas perdre ce rôle.
 * - Un compte qui porte un historique métier n'est jamais supprimé
 *   physiquement : il est désactivé (décision Q9). Désactivation et
 *   réactivation suivent les mêmes protections que le blocage ; le dernier
 *   SuperAdmin actif ne peut être ni désactivé ni supprimé.
 * - Un Admin peut attribuer le rôle Admin à un autre compte (décision
 *   validée) ; le rôle SuperAdmin reste réservé au SuperAdmin.
 */
class UserPolicy
{
    private function gere(User $acteur): bool
    {
        return Capacites::autorise($acteur, 'gerer-utilisateurs');
    }

    private function peutAgirSur(User $acteur, User $cible): bool
    {
        return ! $cible->hasRole('SuperAdmin') || $acteur->hasRole('SuperAdmin');
    }

    public function viewAny(User $acteur): bool
    {
        return $this->gere($acteur);
    }

    public function create(User $acteur): bool
    {
        return $this->gere($acteur);
    }

    public function view(User $acteur, User $cible): bool
    {
        return (int) $acteur->id === (int) $cible->id || $this->gere($acteur);
    }

    /**
     * Attribution ou retrait de l'accès INDIVIDUEL au journal d'audit :
     * administrateur habilité à gérer les comptes (gerer-utilisateurs), sur
     * un compte qu'il peut gérer (un SuperAdmin seulement par un SuperAdmin),
     * jamais sur son propre compte.
     */
    public function gererAccesJournalAudit(User $acteur, User $cible): bool
    {
        return (int) $acteur->id !== (int) $cible->id && $this->gere($acteur) && $this->peutAgirSur($acteur, $cible);
    }

    /** Son propre compte (mot de passe), ou un compte géré. */
    public function update(User $acteur, User $cible): bool
    {
        if ((int) $acteur->id === (int) $cible->id) {
            return true;
        }

        return $this->gere($acteur) && $this->peutAgirSur($acteur, $cible);
    }

    /**
     * Attribution de rôles à un AUTRE compte.
     *
     * @param  list<string>  $roles  rôles demandés
     */
    public function attribuerRoles(User $acteur, User $cible, array $roles): bool
    {
        if ((int) $acteur->id === (int) $cible->id || ! $this->gere($acteur)) {
            return false;
        }

        $toucheSuperAdmin = in_array('SuperAdmin', $roles, true) || $cible->hasRole('SuperAdmin');

        if ($toucheSuperAdmin && ! $acteur->hasRole('SuperAdmin')) {
            return false;
        }

        // Le dernier SuperAdmin actif ne peut pas perdre ce rôle.
        if ($cible->hasRole('SuperAdmin') && ! in_array('SuperAdmin', $roles, true)) {
            return self::autreSuperAdminActif($cible);
        }

        return true;
    }

    /** Rôles qu'un acteur peut attribuer (création, import). */
    public function attribuerRolesALaCreation(User $acteur, array $roles): bool
    {
        return $this->gere($acteur)
            && (! in_array('SuperAdmin', $roles, true) || $acteur->hasRole('SuperAdmin'));
    }

    public function bloquer(User $acteur, User $cible): bool
    {
        return $this->gere($acteur)
            && (int) $acteur->id !== (int) $cible->id
            && $this->peutAgirSur($acteur, $cible)
            && (! $cible->hasRole('SuperAdmin') || $cible->bloque || self::autreSuperAdminActif($cible));
    }

    public function desactiver(User $acteur, User $cible): bool
    {
        return $this->gere($acteur)
            && (int) $acteur->id !== (int) $cible->id
            && $this->peutAgirSur($acteur, $cible)
            && (! $cible->hasRole('SuperAdmin') || self::autreSuperAdminActif($cible));
    }

    public function delete(User $acteur, User $cible): bool
    {
        return $this->gere($acteur)
            && (int) $acteur->id !== (int) $cible->id
            && $this->peutAgirSur($acteur, $cible)
            && ! self::porteUnHistorique($cible)
            && (! $cible->hasRole('SuperAdmin') || self::autreSuperAdminActif($cible));
    }

    /** Existe-t-il un autre SuperAdmin actif (ni bloqué ni désactivé) ? */
    public static function autreSuperAdminActif(User $cible): bool
    {
        return User::role('SuperAdmin')
            ->where('id', '!=', $cible->id)
            ->where('bloque', false)
            ->whereNull('desactive_le')
            ->exists();
    }

    /**
     * Lot U (C5, décision U-8) : toutes les colonnes qui désignent un compte
     * dans une trace historique (auteur, demandeur, valideur, compteur,
     * titulaire, journal). Leurs clés étrangères effaceraient ou mettraient à
     * vide la trace si le compte était supprimé physiquement. La liste est
     * contrôlée par un test : toute clé étrangère vers users doit y figurer.
     *
     * @var array<string, list<string>>
     */
    public const REFERENCES_HISTORIQUES = [
        'demandes' => ['user_id', 'superieur_id', 'gestionnaire_id', 'validateur_final_id', 'reception_par'],
        'mouvement_stocks' => ['user_id'],
        'commandes' => ['soumise_par', 'validee_par'],
        'receptions_commandes' => ['user_id'],
        'interims_validation' => ['user_id', 'remplace_id', 'designe_par', 'revoque_par'],
        'inventaires' => ['cree_par', 'soumis_par', 'valide_par', 'abandonne_par'],
        'inventaire_lignes' => ['compte_par'],
        'historique_inventaires' => ['effectue_par'],
        'historique_demandes' => ['effectue_par'],
        'historique_commandes' => ['effectue_par'],
        'historique_roles' => ['user_id', 'effectue_par'],
        'historique_superieurs' => ['ancien_superieur_id', 'nouveau_superieur_id', 'designe_par'],
        'historique_entites' => ['effectue_par'],
        'corrections_cout_stock_initial' => ['effectue_par'],
        'regularisations_stock_initial' => ['effectue_par'],
        'users' => ['desactive_par'],
        // Lot JF : paramétrage des jours fériés et son journal.
        'jours_feries' => ['cree_par', 'desactive_par'],
        'historique_jours_feries' => ['effectue_par'],
        // Lots J et L1 : journaux des référentiels et des comptes.
        'historique_referentiels' => ['effectue_par'],
        'historique_comptes' => ['user_id', 'effectue_par'],
    ];

    /**
     * Le compte porte-t-il une trace historique (au sens de U-8) ? Si oui, il
     * n'est jamais supprimé physiquement : il est désactivé (Q9).
     */
    public static function porteUnHistorique(User $cible): bool
    {
        $id = (int) $cible->id;

        foreach (self::REFERENCES_HISTORIQUES as $table => $colonnes) {
            $existe = DB::table($table)
                ->where(function ($q) use ($colonnes, $id) {
                    foreach ($colonnes as $colonne) {
                        $q->orWhere($colonne, $id);
                    }
                })
                ->when($table === 'users', fn ($q) => $q->where('id', '!=', $id))
                ->exists();

            if ($existe) {
                return true;
            }
        }

        return false;
    }

    /** Noms de rôles existants (contrôle des valeurs reçues). */
    public static function rolesExistants(): array
    {
        return Role::pluck('name')->all();
    }
}

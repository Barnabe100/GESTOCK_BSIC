<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

/**
 * Module de sauvegarde : rôles ExploitantSauvegarde et
 * ApprobateurRestauration (séparation des responsabilités).
 *
 * - ExploitantSauvegarde : consultation, sauvegardes manuelles,
 *   vérifications, protections, suppressions, politiques et demandes de
 *   restauration ;
 * - ApprobateurRestauration : consultation et approbation (jamais de sa
 *   propre demande) ;
 * - l'exécution technique est faite par le processus dédié (planificateur
 *   ou ligne de commande), jamais par le processus web.
 *
 * Les permissions n'appartiennent qu'à ces rôles : elles sont retirées de
 * tout autre rôle (SuperAdmin et Admin compris) et de toute attribution
 * individuelle. Les rôles ne sont attribués à PERSONNE : attribution
 * explicite par un administrateur habilité (historique des rôles).
 *
 * Idempotente. Créée, NON exécutée sur une base réelle.
 */
return new class extends Migration
{
    public const ROLES = [
        'ExploitantSauvegarde' => ['acces-sauvegardes', 'exploitation-sauvegardes'],
        'ApprobateurRestauration' => ['acces-sauvegardes', 'approbation-restaurations'],
    ];

    public function up(): void
    {
        $registrar = app(PermissionRegistrar::class);
        $registrar->forgetCachedPermissions();
        $cleRole = config('permission.column_names.role_pivot_key') ?? 'role_id';
        $clePermission = config('permission.column_names.permission_pivot_key') ?? 'permission_id';

        $roles = [];
        foreach (self::ROLES as $nomRole => $permissions) {
            $role = Role::findOrCreate($nomRole, 'web');
            $roles[$nomRole] = $role->id;
            foreach ($permissions as $nomPermission) {
                $role->givePermissionTo(Permission::findOrCreate($nomPermission, 'web'));
            }
        }

        foreach (array_unique(array_merge(...array_values(self::ROLES))) as $nomPermission) {
            $permission = Permission::findByName($nomPermission, 'web');
            $autorises = array_values(array_map(
                fn ($nomRole) => $roles[$nomRole],
                array_keys(array_filter(self::ROLES, fn ($p) => in_array($nomPermission, $p, true)))
            ));
            DB::table(config('permission.table_names.role_has_permissions'))
                ->where($clePermission, $permission->id)->whereNotIn($cleRole, $autorises)->delete();
            DB::table(config('permission.table_names.model_has_permissions'))
                ->where($clePermission, $permission->id)->delete();
        }

        $registrar->forgetCachedPermissions();
    }

    public function down(): void
    {
        $registrar = app(PermissionRegistrar::class);
        $registrar->forgetCachedPermissions();
        Role::whereIn('name', array_keys(self::ROLES))->where('guard_name', 'web')->get()->each->delete();
        Permission::whereIn('name', ['acces-sauvegardes', 'exploitation-sauvegardes', 'approbation-restaurations'])
            ->where('guard_name', 'web')->get()->each->delete();
        $registrar->forgetCachedPermissions();
    }
};

<?php

use Illuminate\Database\Migrations\Migration;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

/**
 * Module Inventaire : rôles ControleurStock et ValidateurInventaire, avec
 * leurs permissions gerer-inventaires et valider-inventaires.
 *
 * Idempotente (findOrCreate, givePermissionTo sans doublon). Aucun rôle
 * existant n'est modifié et aucun rôle n'est attribué à un utilisateur :
 * l'attribution est explicite (fiche utilisateur, Admin ou SuperAdmin), le
 * SuperAdmin compris (les capacités exigent le rôle ET la permission).
 *
 * Créée, NON exécutée sur une base réelle.
 */
return new class extends Migration
{
    public const ROLES = [
        'ControleurStock' => 'gerer-inventaires',
        'ValidateurInventaire' => 'valider-inventaires',
    ];

    public function up(): void
    {
        $registrar = app(PermissionRegistrar::class);
        $registrar->forgetCachedPermissions();

        foreach (self::ROLES as $role => $permission) {
            Permission::findOrCreate($permission, 'web');
            Role::findOrCreate($role, 'web')->givePermissionTo($permission);
        }

        $registrar->forgetCachedPermissions();
    }

    public function down(): void
    {
        $registrar = app(PermissionRegistrar::class);
        $registrar->forgetCachedPermissions();

        Role::whereIn('name', array_keys(self::ROLES))->where('guard_name', 'web')->get()->each->delete();
        Permission::whereIn('name', array_values(self::ROLES))->where('guard_name', 'web')->get()->each->delete();

        $registrar->forgetCachedPermissions();
    }
};

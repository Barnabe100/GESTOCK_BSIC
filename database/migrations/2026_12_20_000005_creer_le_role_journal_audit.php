<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

/**
 * Journal d'audit : rôle métier « JournalAudit ».
 *
 * - Le rôle JournalAudit est créé avec la permission consulter-journal-audit ;
 *   il n'est attribué à AUCUN utilisateur (attribution explicite par un
 *   administrateur habilité, dans la gestion des utilisateurs, tracée dans
 *   l'historique des rôles).
 * - La permission n'appartient qu'à ce rôle : elle est retirée de tout autre
 *   rôle (SuperAdmin, Admin, Gestionnaire compris) et de toute attribution
 *   individuelle directe. Aucun accès implicite ne subsiste : par défaut,
 *   personne ne consulte le journal.
 *
 * Idempotente (findOrCreate, suppressions ciblées). Créée, NON exécutée sur
 * une base réelle.
 */
return new class extends Migration
{
    public const ROLE = 'JournalAudit';

    public const PERMISSION = 'consulter-journal-audit';

    public function up(): void
    {
        $registrar = app(PermissionRegistrar::class);
        $registrar->forgetCachedPermissions();

        $permission = Permission::findOrCreate(self::PERMISSION, 'web');
        $role = Role::findOrCreate(self::ROLE, 'web');
        $role->givePermissionTo($permission);

        // Permission réservée au rôle JournalAudit.
        DB::table(config('permission.table_names.role_has_permissions'))
            ->where(config('permission.column_names.permission_pivot_key') ?? 'permission_id', $permission->id)
            ->where(config('permission.column_names.role_pivot_key') ?? 'role_id', '!=', $role->id)
            ->delete();
        // Aucune attribution individuelle directe.
        DB::table(config('permission.table_names.model_has_permissions'))
            ->where(config('permission.column_names.permission_pivot_key') ?? 'permission_id', $permission->id)
            ->delete();

        $registrar->forgetCachedPermissions();
    }

    public function down(): void
    {
        $registrar = app(PermissionRegistrar::class);
        $registrar->forgetCachedPermissions();

        Role::where('name', self::ROLE)->where('guard_name', 'web')->get()->each->delete();
        Permission::where('name', self::PERMISSION)->where('guard_name', 'web')->get()->each->delete();

        $registrar->forgetCachedPermissions();
    }
};

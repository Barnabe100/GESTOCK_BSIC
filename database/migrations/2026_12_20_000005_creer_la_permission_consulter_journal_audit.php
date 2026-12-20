<?php

use Illuminate\Database\Migrations\Migration;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

/**
 * Journal d'audit : la consultation devient une PERMISSION Spatie
 * (consulter-journal-audit), attribuable à un rôle (héritage) ou directement
 * à un utilisateur (attribution individuelle, journalisée).
 *
 * Accès inchangé lors de la mise à jour : la permission est accordée aux
 * seuls rôles qui consultaient déjà le journal (SuperAdmin, Admin,
 * Gestionnaire), s'ils existent. Aucune attribution individuelle n'est faite,
 * aucun autre rôle n'est modifié.
 *
 * Idempotente (findOrCreate, givePermissionTo sans doublon). Créée, NON
 * exécutée sur une base réelle.
 */
return new class extends Migration
{
    public const PERMISSION = 'consulter-journal-audit';

    public const ROLES_ACTUELS = ['SuperAdmin', 'Admin', 'Gestionnaire'];

    public function up(): void
    {
        $registrar = app(PermissionRegistrar::class);
        $registrar->forgetCachedPermissions();

        Permission::findOrCreate(self::PERMISSION, 'web');
        Role::whereIn('name', self::ROLES_ACTUELS)->where('guard_name', 'web')->get()
            ->each(fn (Role $role) => $role->givePermissionTo(self::PERMISSION));

        $registrar->forgetCachedPermissions();
    }

    public function down(): void
    {
        $registrar = app(PermissionRegistrar::class);
        $registrar->forgetCachedPermissions();

        // Supprime la permission et ses attributions (rôles et utilisateurs).
        Permission::where('name', self::PERMISSION)->where('guard_name', 'web')->get()->each->delete();

        $registrar->forgetCachedPermissions();
    }
};

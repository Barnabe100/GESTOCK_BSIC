<?php

namespace App\Autorisation;

use App\Comptes\JournalComptes;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

/**
 * Accès au journal d'audit : permission Spatie « consulter-journal-audit ».
 *
 * - héritée d'un rôle (configuration : RolesAndPermissionsSeeder et la
 *   migration 2026_12_20_000005 ; SuperAdmin, Admin, Gestionnaire par défaut) ;
 * - ou attribuée DIRECTEMENT à un utilisateur, à titre individuel, par un
 *   administrateur habilité (UserPolicy::gererAccesJournalAudit), jamais à
 *   soi-même ; chaque attribution et chaque retrait sont journalisés
 *   (historique_comptes).
 *
 * Le retrait individuel ne touche que l'attribution directe : un accès
 * toujours accordé par un rôle est conservé (et signalé).
 */
class AccesJournalAudit
{
    public const PERMISSION = 'consulter-journal-audit';

    /**
     * @return array{roles: list<string>, directe: bool, effectif: bool}
     *               roles : rôles de l'utilisateur qui portent la permission
     */
    public static function etat(User $u): array
    {
        $roles = $u->roles()->whereHas('permissions', fn ($q) => $q->where('name', self::PERMISSION))
            ->orderBy('name')->pluck('name')->all();
        $directe = $u->permissions()->where('name', self::PERMISSION)->exists();

        return ['roles' => $roles, 'directe' => $directe, 'effectif' => $roles !== [] || $directe];
    }

    /** @return list<string> rôles qui portent la permission (configuration) */
    public static function rolesAutorises(): array
    {
        return Role::whereHas('permissions', fn ($q) => $q->where('name', self::PERMISSION))
            ->orderBy('name')->pluck('name')->all();
    }

    /** Renvoie false si l'utilisateur avait déjà l'attribution directe (rien d'écrit). */
    public function accorder(User $cible, User $par): bool
    {
        return DB::transaction(function () use ($cible, $par) {
            $cible = User::whereKey($cible->id)->lockForUpdate()->firstOrFail();
            if ($cible->permissions()->where('name', self::PERMISSION)->exists()) {
                return false;
            }
            $cible->givePermissionTo(Permission::findByName(self::PERMISSION, 'web'));
            app(JournalComptes::class)->consigner($cible, 'attribution_permission', $par, [
                'permission' => self::PERMISSION,
                'roles_portant_la_permission' => self::etat($cible)['roles'],
            ]);
            app(PermissionRegistrar::class)->forgetCachedPermissions();

            return true;
        });
    }

    /** Renvoie false si l'utilisateur n'avait pas d'attribution directe (rien d'écrit). */
    public function retirer(User $cible, User $par): bool
    {
        return DB::transaction(function () use ($cible, $par) {
            $cible = User::whereKey($cible->id)->lockForUpdate()->firstOrFail();
            if (! $cible->permissions()->where('name', self::PERMISSION)->exists()) {
                return false;
            }
            // revokePermissionTo ne retire que l'attribution DIRECTE.
            $cible->revokePermissionTo(self::PERMISSION);
            app(JournalComptes::class)->consigner($cible, 'retrait_permission', $par, [
                'permission' => self::PERMISSION,
                'acces_conserve_par_role' => self::etat($cible)['roles'],
            ]);
            app(PermissionRegistrar::class)->forgetCachedPermissions();

            return true;
        });
    }
}

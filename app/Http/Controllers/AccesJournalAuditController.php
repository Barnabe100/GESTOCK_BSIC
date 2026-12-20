<?php

namespace App\Http\Controllers;

use App\Autorisation\AccesJournalAudit;
use App\Http\Controllers\Concerns\ResoutIdentifiantsPublics;
use App\Models\User;
use Illuminate\Http\Request;

/**
 * Gestion de l'accès au journal d'audit : vue d'ensemble (rôles qui portent
 * la permission, utilisateurs ayant une attribution individuelle) et
 * attribution / retrait individuels depuis la fiche d'un utilisateur.
 * Réservé aux administrateurs habilités (route : can:gerer-utilisateurs ;
 * action : UserPolicy::gererAccesJournalAudit, jamais sur soi-même).
 */
class AccesJournalAuditController extends Controller
{
    use ResoutIdentifiantsPublics;

    public const MESSAGE_ACCORDE = 'Accès individuel au journal d’audit accordé.';

    public const MESSAGE_DEJA_ACCORDE = 'Cet utilisateur dispose déjà d’un accès individuel au journal d’audit.';

    public const MESSAGE_RETIRE = 'Accès individuel au journal d’audit retiré.';

    public const MESSAGE_RETIRE_ROLE_CONSERVE = 'Accès individuel retiré ; l’accès reste accordé par le rôle : :roles.';

    public const MESSAGE_AUCUN_INDIVIDUEL = 'Cet utilisateur n’a pas d’accès individuel au journal d’audit.';

    public function index()
    {
        $individuels = User::whereHas('permissions', fn ($q) => $q->where('name', AccesJournalAudit::PERMISSION))
            ->with('roles')->orderBy('name')->orderBy('prenom')->get();

        return view('acces-journal-audit.index', [
            'rolesAutorises' => AccesJournalAudit::rolesAutorises(),
            'individuels' => $individuels,
        ]);
    }

    public function accorder(Request $request, $id, AccesJournalAudit $acces)
    {
        $cible = $this->trouverParIdentifiantPublic(User::class, $id);
        $this->authorize('gererAccesJournalAudit', $cible);

        return $acces->accorder($cible, $request->user())
            ? back()->with('success', self::MESSAGE_ACCORDE)
            : back()->with('info', self::MESSAGE_DEJA_ACCORDE);
    }

    public function retirer(Request $request, $id, AccesJournalAudit $acces)
    {
        $cible = $this->trouverParIdentifiantPublic(User::class, $id);
        $this->authorize('gererAccesJournalAudit', $cible);

        if (! $acces->retirer($cible, $request->user())) {
            return back()->with('info', self::MESSAGE_AUCUN_INDIVIDUEL);
        }
        $roles = AccesJournalAudit::etat($cible->fresh())['roles'];

        return back()->with('success', $roles === []
            ? self::MESSAGE_RETIRE
            : str_replace(':roles', implode(', ', $roles), self::MESSAGE_RETIRE_ROLE_CONSERVE));
    }
}

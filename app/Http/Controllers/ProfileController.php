<?php

namespace App\Http\Controllers;

use App\Comptes\JournalComptes;
use App\Http\Requests\ProfileUpdateRequest;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Redirect;
use Illuminate\View\View;

/**
 * Espace personnel de l'utilisateur connecté, en deux rubriques distinctes :
 *
 * - « Mon profil » (profil / mettreAJourProfil) : informations personnelles
 *   (prénom, nom) ; e-mail, rattachement et rôles affichés en lecture seule
 *   (gérés par l'administration) ;
 * - « Mon compte » (edit) : authentification, c'est-à-dire le changement du
 *   mot de passe (Auth\PasswordController), seul endroit où un utilisateur
 *   modifie son propre mot de passe.
 */
class ProfileController extends Controller
{
    public const MESSAGE_PROFIL_ENREGISTRE = 'Vos informations personnelles ont été enregistrées.';

    public const MESSAGE_PROFIL_INCHANGE = 'Aucune modification : vos informations personnelles sont inchangées.';

    /** « Mon profil » : consultation et modification des informations personnelles. */
    public function profil(Request $request): View
    {
        return view('profile.profil', [
            'user' => $request->user()->load(['agence', 'departement', 'service', 'roles']),
        ]);
    }

    public function mettreAJourProfil(ProfileUpdateRequest $request): RedirectResponse
    {
        $user = $request->user();
        $avant = $user->only(['prenom', 'name']);
        $apres = ['prenom' => $request->validated('prenom'), 'name' => $request->validated('name')];
        $modifies = array_keys(array_filter($apres, fn ($v, $c) => (string) $avant[$c] !== (string) $v, ARRAY_FILTER_USE_BOTH));

        if ($modifies === []) {
            return Redirect::route('mon.profil')->with('info', self::MESSAGE_PROFIL_INCHANGE);
        }

        // Écriture et journal (C6) dans la même transaction : valeurs avant /
        // après des seuls champs modifiés.
        DB::transaction(function () use ($user, $avant, $apres, $modifies) {
            $user->forceFill($apres)->save();
            app(JournalComptes::class)->consigner($user, 'modification', $user, [
                'avant' => array_intersect_key($avant, array_flip($modifies)),
                'apres' => array_intersect_key($apres, array_flip($modifies)),
            ]);
        });

        return Redirect::route('mon.profil')->with('success', self::MESSAGE_PROFIL_ENREGISTRE);
    }

    /** « Mon compte » : changement du mot de passe. */
    public function edit(Request $request): View
    {
        return view('profile.edit', [
            'user' => $request->user(),
        ]);
    }

    /**
     * Suppression de son propre compte : refusée (lot 1, L1-3).
     *
     * Supprimer un utilisateur supprime en cascade ses demandes et leurs
     * lignes (clé étrangère demandes.user_id), donc l'historique des sorties
     * de stock. Les comptes sont gérés par les administrateurs.
     * Le contrôle du mot de passe est conservé à l'identique ; l'erreur est
     * renvoyée dans le sac « userDeletion » déjà prévu par la vue.
     */
    public function destroy(Request $request): RedirectResponse
    {
        $request->validateWithBag('userDeletion', [
            'password' => ['required', 'current_password'],
        ]);

        return Redirect::back()->withErrors(
            ['password' => "La suppression de compte n'est pas autorisée. Contactez l'administrateur."],
            'userDeletion'
        );
    }
}

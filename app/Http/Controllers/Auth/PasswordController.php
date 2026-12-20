<?php

namespace App\Http\Controllers\Auth;

use App\Comptes\JournalComptes;
use App\Comptes\PolitiqueMotDePasse;
use App\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

class PasswordController extends Controller
{
    public const MESSAGE_MOT_DE_PASSE_IDENTIQUE = 'Le nouveau mot de passe doit être différent du mot de passe actuel.';

    /**
     * Update the user's password.
     */
    public function update(Request $request): RedirectResponse
    {
        // Socle des droits : même politique que le changement obligatoire
        // (ForcePasswordController) et que le profil (UserController), avec
        // les messages existants ; un changement conforme lève l'obligation.
        // Lot U (C7) : politique unique des mots de passe (PolitiqueMotDePasse).
        $validated = $request->validateWithBag('updatePassword', [
            'current_password' => ['required', 'current_password'],
            'password' => PolitiqueMotDePasse::regles(),
        ], PolitiqueMotDePasse::messages());

        $user = $request->user();

        // Même exigence que l'ancien chemin de la fiche personnelle : le
        // nouveau mot de passe doit différer de l'actuel.
        if (Hash::check($validated['password'], $user->password)) {
            return back()->withErrors(['password' => self::MESSAGE_MOT_DE_PASSE_IDENTIQUE], 'updatePassword');
        }

        // « Mon compte » est le seul chemin par lequel un utilisateur change
        // son propre mot de passe : changement journalisé (C6), jamais le mot
        // de passe lui-même.
        DB::transaction(function () use ($user, $validated) {
            $user->update([
                'password' => Hash::make($validated['password']),
                'force_password_change' => false,
            ]);
            app(JournalComptes::class)->consigner($user, 'changement_mot_de_passe', $user);
        });

        return back()->with('status', 'password-updated');
    }
}

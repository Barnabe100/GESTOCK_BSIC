<?php

namespace App\Http\Controllers\Auth;

use App\Comptes\PolitiqueMotDePasse;
use App\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;

class PasswordController extends Controller
{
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

        $request->user()->update([
            'password' => Hash::make($validated['password']),
            'force_password_change' => false,
        ]);

        return back()->with('status', 'password-updated');
    }
}

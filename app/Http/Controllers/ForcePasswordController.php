<?php

namespace App\Http\Controllers;

use App\Comptes\PolitiqueMotDePasse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Auth;


class ForcePasswordController extends Controller
{
    public function show()
    {
        return view(
            'auth.force-password-change'
        );
    }

    public function update(Request $request)
    {
        // Lot U (C7) : politique unique des mots de passe.
        $request->validate(
            ['password' => PolitiqueMotDePasse::regles()],
            PolitiqueMotDePasse::messages()
        );

        if (
            Hash::check(
                $request->password,
                auth()->user()->password
            )
        ) {

            return back()
                ->withErrors([

                    'password' =>

                    'Le nouveau mot de passe doit être différent du mot de passe actuel.'

                ]);
        }

        $user = Auth::user();

        $user->update([

            'password' => Hash::make(
                $request->password
            ),

            'force_password_change' => false

        ]);

        return redirect()
            ->route('dashboard')
            ->with(
                'success',
                'Mot de passe modifié avec succès.'
            );
    }
}

<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Password;
use Illuminate\View\View;

class PasswordResetLinkController extends Controller
{
    public const MESSAGE_NEUTRE = 'Si un compte correspond à cette adresse, un lien de réinitialisation vient de lui être envoyé. Il est valable '
        .'pendant une durée limitée et ne peut servir qu’une fois.';

    /**
     * Display the password reset link request view.
     */
    public function create(): View
    {
        return view('auth.forgot-password');
    }

    /**
     * Handle an incoming password reset link request.
     *
     * @throws \Illuminate\Validation\ValidationException
     */
    public function store(Request $request): RedirectResponse
    {
        $request->validate([
            'email' => ['required', 'email'],
        ], [
            'email.required' => 'L\'adresse e-mail est obligatoire.',
            'email.email' => 'L\'adresse e-mail est invalide.',
        ]);

        // Lot U (C4) : réponse NEUTRE, identique que le compte existe ou non,
        // et que la demande soit acceptée ou retardée par le délai par compte :
        // elle ne révèle jamais l'existence d'une adresse. Le lien envoyé est
        // temporaire et à usage unique (courtier de réinitialisation).
        Password::sendResetLink($request->only('email'));

        return back()->with('status', self::MESSAGE_NEUTRE);
    }
}

<?php

namespace App\Http\Controllers\Auth;

use App\Comptes\PolitiqueMotDePasse;
use App\Http\Controllers\Controller;
use App\Notifications\MotDePasseReinitialise;
use Illuminate\Auth\Events\PasswordReset;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Str;
use Illuminate\View\View;

class NewPasswordController extends Controller
{
    /**
     * Display the password reset view.
     */
    public function create(Request $request): View
    {
        return view('auth.reset-password', ['request' => $request]);
    }

    /** Lot U (C4) : messages en français ; un lien invalide ne révèle pas si le compte existe. */
    public const MESSAGE_REINITIALISE = 'Votre mot de passe a été réinitialisé. Vous pouvez vous connecter.';

    public const MESSAGE_LIEN_INVALIDE = 'Ce lien de réinitialisation est invalide, a expiré ou a déjà été utilisé. Demandez un nouveau lien.';

    /**
     * Lot U (C4, U-6) : réinitialisation par le lien reçu par e-mail.
     *
     * - Politique unique des mots de passe (PolitiqueMotDePasse).
     * - Lien temporaire (config/auth.php, « expire ») et à usage unique : le
     *   jeton est supprimé par le courtier dès la réinitialisation.
     * - Le mot de passe est CHOISI par le titulaire du compte : comme pour le
     *   changement imposé et le profil, un changement conforme lève
     *   l'obligation de changer le mot de passe à la connexion.
     * - Le blocage et la désactivation du compte ne sont JAMAIS modifiés :
     *   un compte bloqué ou désactivé le reste, et ne peut pas se connecter.
     * - Le titulaire est averti par e-mail (MotDePasseReinitialise) ; aucun
     *   mot de passe n'est écrit dans les journaux.
     *
     * @throws \Illuminate\Validation\ValidationException
     */
    public function store(Request $request): RedirectResponse
    {
        $request->validate([
            'token' => ['required'],
            'email' => ['required', 'email'],
            'password' => PolitiqueMotDePasse::regles(),
        ], PolitiqueMotDePasse::messages() + [
            'email.required' => 'L\'adresse e-mail est obligatoire.',
            'email.email' => 'L\'adresse e-mail est invalide.',
        ]);

        $status = Password::reset(
            $request->only('email', 'password', 'password_confirmation', 'token'),
            function ($user) use ($request) {
                $user->forceFill([
                    'password' => Hash::make($request->password),
                    'remember_token' => Str::random(60),
                    'force_password_change' => false,
                ])->save();

                // Lot L1 (C6) : réinitialisation par lien de courriel journalisée
                // (le titulaire est l'auteur ; jamais le mot de passe).
                app(\App\Comptes\JournalComptes::class)->consigner($user, 'reinitialisation_par_courriel', $user);

                event(new PasswordReset($user));

                try {
                    $user->notify(new MotDePasseReinitialise());
                } catch (\Throwable $e) {
                    // La réinitialisation est faite ; l'avertissement n'a pas pu
                    // partir (messagerie indisponible). Jamais le mot de passe.
                    Log::warning('Avertissement de réinitialisation non envoyé au compte '.$user->getKey().' : '.$e->getMessage());
                }
            }
        );

        return $status == Password::PASSWORD_RESET
                    ? redirect()->route('login')->with('status', self::MESSAGE_REINITIALISE)
                    : back()->withInput($request->only('email'))
                            ->withErrors(['email' => self::MESSAGE_LIEN_INVALIDE]);
    }
}

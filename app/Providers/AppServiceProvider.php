<?php

namespace App\Providers;

use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Pagination\Paginator;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        // Lot JF (JF-5) : lecture unique des jours fériés, une fois par requête.
        $this->app->singleton(\App\TableauxDeBord\LectureJoursFeries::class);
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        // E1 : liens de pagination côté serveur au format de l'interface (Bootstrap 5).
        Paginator::useBootstrapFive();

        // A2 : format d'affichage unique des dates (jj-mm-aaaa), voir App\Support\FormatDate.
        Blade::directive('dateJour', fn ($valeur) => "<?php echo e(\\App\\Support\\FormatDate::jour($valeur)); ?>");
        Blade::directive('dateHeure', fn ($valeur) => "<?php echo e(\\App\\Support\\FormatDate::jourHeure($valeur)); ?>");

        // Lot U (C4, U-6) : courriel de réinitialisation en français. Lien
        // natif (jeton du courtier, temporaire et à usage unique) inchangé.
        ResetPassword::toMailUsing(function ($notifiable, string $token) {
            $minutes = (int) config('auth.passwords.'.config('auth.defaults.passwords').'.expire');

            return (new MailMessage)
                ->subject('GESTOK : réinitialisation de votre mot de passe')
                ->greeting('Bonjour,')
                ->line('Vous recevez ce message parce qu’une réinitialisation du mot de passe de votre compte GESTOK a été demandée.')
                ->action('Réinitialiser le mot de passe', url(route('password.reset', [
                    'token' => $token,
                    'email' => $notifiable->getEmailForPasswordReset(),
                ], false)))
                ->line("Ce lien est valable {$minutes} minutes et ne peut servir qu’une fois.")
                ->line('Si vous n’avez pas demandé cette réinitialisation, ignorez ce message : votre mot de passe reste inchangé.')
                ->salutation('GESTOK');
        });
    }
}

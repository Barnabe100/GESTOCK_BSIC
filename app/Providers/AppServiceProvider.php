<?php

namespace App\Providers;

use Illuminate\Support\Facades\Blade;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        //
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        // A2 : format d'affichage unique des dates (jj-mm-aaaa), voir App\Support\FormatDate.
        Blade::directive('dateJour', fn ($valeur) => "<?php echo e(\\App\\Support\\FormatDate::jour($valeur)); ?>");
        Blade::directive('dateHeure', fn ($valeur) => "<?php echo e(\\App\\Support\\FormatDate::jourHeure($valeur)); ?>");
    }
}

<?php

namespace App\Console;

use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Console\Kernel as ConsoleKernel;

class Kernel extends ConsoleKernel
{
    /**
     * Define the application's command schedule.
     */
    protected function schedule(Schedule $schedule): void
    {
        // Lot L2 (M-06) : relances des dossiers en retard, chaque jour ouvré à
        // 7 h 45 (heure du serveur). Aucune clôture automatique. Nécessite la
        // tâche cron « php artisan schedule:run » sur le serveur (à installer
        // par l'équipe habilitée, voir docs/PROCEDURE_MISE_A_JOUR_GESTOK.md).
        $schedule->command('gestok:relances')->weekdays()->at('07:45')->withoutOverlapping();
    }

    /**
     * Register the commands for the application.
     */
    protected function commands(): void
    {
        $this->load(__DIR__.'/Commands');

        require base_path('routes/console.php');
    }
}

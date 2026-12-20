<?php

namespace App\Console\Commands\Sauvegardes;

use App\Sauvegardes\PlanificateurSauvegardes;
use Illuminate\Console\Command;

class SauvegardePlanificateur extends Command
{
    protected $signature = 'gestok:sauvegarde:planificateur';

    protected $description = 'Passage du planificateur des sauvegardes (lancé chaque minute par schedule:run)';

    public function handle(PlanificateurSauvegardes $planificateur): int
    {
        foreach ($planificateur->passer() as $ligne) {
            $this->line($ligne);
        }

        return self::SUCCESS;
    }
}

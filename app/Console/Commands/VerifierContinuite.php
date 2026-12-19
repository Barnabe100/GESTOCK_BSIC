<?php

namespace App\Console\Commands;

use App\Organisation\ContinuiteOperations;
use Illuminate\Console\Command;

/**
 * Lot K (E-04) : alertes de continuité, en lecture seule. Code de sortie 1
 * si au moins une alerte critique (rôle sans titulaire, dossier bloqué).
 */
class VerifierContinuite extends Command
{
    protected $signature = 'gestok:continuite';

    protected $description = 'Alertes de continuité des opérations (lecture seule)';

    public function handle(ContinuiteOperations $continuite): int
    {
        $alertes = $continuite->alertes();
        if ($alertes === []) {
            $this->info('Aucune alerte de continuité.');

            return self::SUCCESS;
        }
        foreach ($alertes as $a) {
            $this->line(sprintf('[%s] %s', $a['niveau'] === 'critique' ? 'CRITIQUE' : 'ATTENTION', $a['message']));
        }

        return collect($alertes)->contains('niveau', 'critique') ? self::FAILURE : self::SUCCESS;
    }
}

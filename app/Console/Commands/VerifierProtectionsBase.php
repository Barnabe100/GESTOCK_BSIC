<?php

namespace App\Console\Commands;

use App\Support\ProtectionsBase;
use Illuminate\Console\Command;

/**
 * Anomalie D : indique si les protections en base sont RÉELLEMENT présentes
 * (lecture seule de information_schema). Code de sortie 1 s'il en manque.
 */
class VerifierProtectionsBase extends Command
{
    protected $signature = 'gestok:verifier-protections-base';

    protected $description = 'Vérifie la présence des déclencheurs de protection des mouvements de stock (lecture seule).';

    public function handle(): int
    {
        $manquants = 0;

        foreach (ProtectionsBase::etat() as $nom => $present) {
            $this->line(sprintf('%-48s %s', $nom, $present ? 'présent' : 'ABSENT'));
            $manquants += $present ? 0 : 1;
        }

        if ($manquants) {
            $this->warn('Protections en base incomplètes : seules les gardes applicatives s’appliquent.');

            return self::FAILURE;
        }

        $this->info('Protections en base présentes.');

        return self::SUCCESS;
    }
}

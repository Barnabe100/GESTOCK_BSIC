<?php

namespace App\Console\Commands;

use App\Support\ProtectionsBase;
use Illuminate\Console\Command;

/**
 * Vérifie, en lecture seule (information_schema), que les protections en base
 * OBLIGATOIRES sont réellement présentes et conformes :
 * - moteur et version (minimum requis), état de la journalisation binaire ;
 * - déclencheurs historiques (anomalie D) et H2e (M-1) : présence, table,
 *   moment, événement, contenu exact, propriétaire (DEFINER) ;
 * - clés étrangères M-2 en RESTRICT (ou NO ACTION).
 *
 * Code de sortie 0 uniquement si tout est conforme ; 1 si une protection est
 * absente, incorrecte ou impossible à vérifier. Aucune donnée n'est modifiée.
 */
class VerifierProtectionsBase extends Command
{
    protected $signature = 'gestok:verifier-protections-base';

    protected $description = 'Vérifie la présence et la conformité des protections en base du stock (déclencheurs et clés RESTRICT), en lecture seule.';

    public function handle(): int
    {
        $controles = ProtectionsBase::verifier();

        foreach ($controles as $c) {
            $this->line(sprintf('[%s] %s : %s', $c['conforme'] ? 'OK' : 'ANOMALIE', $c['controle'], $c['detail']));
        }

        if (! ProtectionsBase::conformes($controles)) {
            $this->error('Protections en base absentes, incorrectes ou impossibles à vérifier : la mise à jour n’est PAS validée. '
                .'Voir docs/PROCEDURE_MISE_A_JOUR_GESTOK.md.');

            return self::FAILURE;
        }

        $this->info('Protections en base présentes et conformes.');

        return self::SUCCESS;
    }
}

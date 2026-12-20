<?php

namespace App\Console\Commands\Sauvegardes;

use App\Models\Sauvegarde;
use App\Sauvegardes\GestionnaireSauvegardes;
use App\Sauvegardes\VerrouOccupeException;
use Illuminate\Console\Command;

class SauvegardeCreer extends Command
{
    protected $signature = 'gestok:sauvegarde:creer
        {--motif= : Motif de la sauvegarde manuelle (ex. avant mise à jour)}
        {--protegee : Protéger la sauvegarde contre la purge automatique (motif obligatoire)}';

    protected $description = 'Crée une sauvegarde manuelle complète, chiffrée et vérifiée de la base de GESTOCK';

    public function handle(GestionnaireSauvegardes $gestionnaire): int
    {
        $motif = trim((string) $this->option('motif')) ?: null;
        if ($this->option('protegee') && $motif === null) {
            $this->error('Une sauvegarde protégée exige un motif (--motif="…").');

            return self::INVALID;
        }
        try {
            $s = $gestionnaire->creer(Sauvegarde::MANUELLE, null, $motif, (bool) $this->option('protegee'));
        } catch (VerrouOccupeException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        if ($s->statut !== Sauvegarde::VERIFIEE) {
            $this->error("Sauvegarde {$s->ulid} : {$s->libelleStatut()}. ".($s->erreur ?? 'Voir l’historique des vérifications.'));

            return self::FAILURE;
        }
        $this->info("Sauvegarde {$s->ulid} créée et vérifiée ({$s->fichier}, ".\App\Sauvegardes\StockageSauvegardes::lisible((int) $s->taille).", SHA-256 {$s->sha256}).");

        return self::SUCCESS;
    }
}

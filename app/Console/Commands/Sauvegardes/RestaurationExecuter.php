<?php

namespace App\Console\Commands\Sauvegardes;

use App\Models\Restauration;
use App\Models\RestaurationDemande;
use App\Sauvegardes\RestaurationBase;
use App\Sauvegardes\SauvegardeException;
use Illuminate\Console\Command;

class RestaurationExecuter extends Command
{
    protected $signature = 'gestok:restauration:executer
        {demande : Identifiant (ULID) d’une demande APPROUVÉE}
        {--appliquer : Exécuter réellement (par défaut : contrôles préalables seulement)}
        {--reconstituer-declencheurs : Reconstituer les déclencheurs obligatoires sous le compte de restauration (propriétaire modifié, tracé)}';

    protected $description = 'Restaure une sauvegarde vers la base NEUVE de la demande approuvée (jamais la base active)';

    public function handle(RestaurationBase $restauration): int
    {
        $d = RestaurationDemande::where('ulid', strtolower((string) $this->argument('demande')))->first();
        if ($d === null) {
            $this->error('Demande introuvable.');

            return self::INVALID;
        }
        $reconstituer = (bool) $this->option('reconstituer-declencheurs');
        if (! $this->option('appliquer')) {
            return $this->call('gestok:restauration:valider', ['demande' => $d->ulid, '--reconstituer-declencheurs' => $reconstituer]);
        }
        try {
            $r = $restauration->executerDemande($d, $reconstituer);
        } catch (SauvegardeException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }
        $this->afficher($r);

        return $r->statut === Restauration::REUSSIE ? self::SUCCESS : self::FAILURE;
    }

    private function afficher(Restauration $r): void
    {
        foreach ((array) ($r->rapport['controles'] ?? []) as $c) {
            $this->line(($c['conforme'] ? '[OK] ' : '[ANOMALIE] ').$c['controle'].(($c['detail'] ?? '') !== '' ? ' — '.$c['detail'] : ''));
        }
        foreach ((array) ($r->rapport['anomalies'] ?? []) as $a) {
            $this->warn('Anomalie : '.$a);
        }
        $r->statut === Restauration::ECHEC ? $this->error('Échec : '.$r->erreur) : $this->info("Base {$r->base_cible} : {$r->libelleStatut()}. Aucune bascule automatique : voir la procédure documentée.");
    }
}

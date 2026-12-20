<?php

namespace App\Console\Commands\Sauvegardes;

use App\Models\Sauvegarde;
use App\Models\SauvegardeVerification;
use App\Sauvegardes\VerificationSauvegarde;
use Illuminate\Console\Command;

class SauvegardeVerifier extends Command
{
    protected $signature = 'gestok:sauvegarde:verifier {sauvegarde : Identifiant (ULID)} {--complete : Vérification complète (déchiffrement et décompression intégrale)}';

    protected $description = 'Vérifie une sauvegarde (standard : empreinte et manifeste ; complète : contenu déchiffré)';

    public function handle(VerificationSauvegarde $verification): int
    {
        $s = Sauvegarde::where('ulid', strtolower((string) $this->argument('sauvegarde')))->first();
        if ($s === null) {
            $this->error('Sauvegarde introuvable.');

            return self::INVALID;
        }
        $niveau = $this->option('complete') ? SauvegardeVerification::COMPLETE : SauvegardeVerification::STANDARD;
        $v = $verification->verifier($s, $niveau);
        foreach ((array) ($v->details['controles'] ?? []) as $c) {
            $this->line(($c['conforme'] ? '[OK] ' : '[ÉCHEC] ').$c['controle'].(isset($c['detail']) ? ' — '.$c['detail'] : ''));
        }
        if ($v->statut !== SauvegardeVerification::REUSSIE) {
            $this->error("Vérification {$niveau} : échec.");

            return self::FAILURE;
        }
        $this->info("Vérification {$niveau} réussie. Statut : ".$s->fresh()->libelleStatut().'.');

        return self::SUCCESS;
    }
}

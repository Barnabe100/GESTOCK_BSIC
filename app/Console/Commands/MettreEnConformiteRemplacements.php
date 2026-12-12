<?php

namespace App\Console\Commands;

use App\Autorisation\Capacites;
use App\Models\InterimValidation;
use App\Models\User;
use App\Services\GestionInterims;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

/**
 * Décision A (01/12/2026) : mise en conformité des remplacements temporaires.
 *
 * Repère les remplacements INTER-ENTITÉS encore actifs (ni révoqués ni
 * terminés) d'après les rattachements réels des comptes, puis, uniquement
 * sur demande explicite (--appliquer, auteur désigné, confirmation), les
 * révoque avec date, auteur et motif. Rien n'est supprimé ; aucune
 * affectation permanente n'est modifiée ; une seconde exécution ne trouve
 * plus rien (idempotente).
 *
 * Production : ne l'exécuter qu'avec une autorisation explicite.
 */
class MettreEnConformiteRemplacements extends Command
{
    protected $signature = 'gestok:remplacements-inter-entites
                            {--appliquer : Révoque les remplacements repérés (par défaut : simulation, aucune modification)}
                            {--par= : Adresse e-mail du compte administrateur enregistré comme auteur de la révocation}';

    protected $description = 'Repère (simulation par défaut) puis, sur demande explicite, révoque les remplacements temporaires inter-entités encore actifs.';

    public function handle(): int
    {
        $appliquer = (bool) $this->option('appliquer');
        $candidats = GestionInterims::remplacementsInterEntitesActifs();

        $this->info($appliquer
            ? 'Mode APPLICATION : les remplacements repérés seront révoqués après confirmation.'
            : 'Mode SIMULATION : aucune donnée ne sera modifiée.');

        if ($candidats->isEmpty()) {
            $this->info('Aucun remplacement inter-entités actif : rien à mettre en conformité.');

            return self::SUCCESS;
        }

        $this->warn($candidats->count().' remplacement(s) inter-entités actif(s) :');
        $this->table(['id', 'Entité remplacée', 'Remplaçant (entité réelle)', 'Titulaire remplacé', 'Période'],
            $candidats->map(fn (InterimValidation $i) => [
                $i->id,
                $i->libelleEntite(),
                trim(($i->remplacant->name ?? '').' '.($i->remplacant->prenom ?? '')).' — '.($i->remplacant?->entiteDeValidation() ? InterimValidation::libelle($i->remplacant->entiteDeValidation()) : 'aucune entité'),
                $i->remplace ? trim($i->remplace->name.' '.$i->remplace->prenom) : 'intérim antérieur',
                \App\Support\FormatDate::jour($i->debut_le).' – '.\App\Support\FormatDate::jour($i->fin_le),
            ])->all());

        if (! $appliquer) {
            $this->info('Simulation terminée : aucune modification. Relancer avec --appliquer --par=<e-mail> pour révoquer.');

            return self::SUCCESS;
        }

        $par = $this->option('par') ? User::where('email', $this->option('par'))->first() : null;

        if (! $par || $par->estDesactive() || $par->bloque || ! Capacites::autorise($par, 'gerer-utilisateurs')) {
            $this->error('Auteur invalide : indiquez avec --par l\'adresse d\'un compte actif autorisé à gérer les utilisateurs.');

            return self::FAILURE;
        }

        if (! $this->confirm('Révoquer ces '.$candidats->count().' remplacement(s), avec le motif « '.GestionInterims::MOTIF_CONFORMITE.' » ?', false)) {
            $this->info('Mise en conformité annulée : aucune modification.');

            return self::SUCCESS;
        }

        $revoques = app(GestionInterims::class)->mettreEnConformite($par);

        Log::warning('gestok:remplacements-inter-entites : remplacements révoqués', ['ids' => $revoques, 'par' => $par->id]);
        $this->info(count($revoques).' remplacement(s) révoqué(s). Historique conservé.');

        return self::SUCCESS;
    }
}

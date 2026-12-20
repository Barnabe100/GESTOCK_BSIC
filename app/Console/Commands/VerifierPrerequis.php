<?php

namespace App\Console\Commands;

use App\Etats\Classement;
use App\Support\ProtectionsBase;
use Illuminate\Console\Command;

/**
 * Contrôle explicite des prérequis de GESTOK (R-01 et audit global) :
 * - extensions PHP dont dépendent les états PDF et Excel ;
 * - migrations en attente (lecture seule : aucune migration n'est lancée) ;
 * - rôles attendus présents (JournalAudit compris) ;
 * - protections en base obligatoires (H2e) : même contrôle, non facultatif,
 *   que gestok:verifier-protections-base.
 * Code retour non nul si un prérequis manque (procédure de mise à jour).
 */
class VerifierPrerequis extends Command
{
    protected $signature = 'gestok:verifier-prerequis';

    protected $description = 'Vérifie les prérequis de GESTOK : extensions PHP, migrations en attente et protections en base (lecture seule)';

    /** Extension => usage. */
    private const EXTENSIONS = [
        'intl' => 'classement alphabétique français des états (Collator)',
        'mbstring' => 'majuscules accentuées, PDF et Excel',
        'dom' => 'génération des PDF (DomPDF)',
        'gd' => 'logo et images des PDF',
        'zip' => 'fichiers Excel (.xlsx)',
        'xml' => 'fichiers Excel (.xlsx)',
    ];

    public function handle(): int
    {
        $lignes = [];
        $manquantes = [];
        foreach (self::EXTENSIONS as $extension => $usage) {
            $ok = extension_loaded($extension);
            $ok || $manquantes[] = $extension;
            $lignes[] = [$extension, $ok ? 'présente' : 'ABSENTE', $usage];
        }
        $this->table(['Extension', 'État', 'Usage'], $lignes);

        if (! Classement::disponible()) {
            $manquantes[] = 'intl (Collator)';
        }

        $migrations = $this->migrationsEnAttente();
        if ($migrations === null) {
            $this->error('Base de données inaccessible ou table des migrations absente : statut des migrations inconnu.');
            $manquantes[] = 'migrations (statut inconnu)';
        } elseif ($migrations !== []) {
            $this->warn(count($migrations).' migration(s) en attente (à appliquer après sauvegarde, avec autorisation) :');
            foreach ($migrations as $m) {
                $this->line('  - '.$m);
            }
            $manquantes[] = count($migrations).' migration(s) en attente';
        } else {
            $this->info('Migrations : toutes appliquées.');
        }

        // H2e : protections en base obligatoires (non facultatif).
        $controles = ProtectionsBase::verifier();
        if (ProtectionsBase::conformes($controles)) {
            $this->info('Protections en base : présentes et conformes ('.(count($controles) - 1).' contrôles).');
        } else {
            $this->error('Protections en base : absentes, incorrectes ou impossibles à vérifier :');
            foreach (array_filter($controles, fn ($c) => ! $c['conforme']) as $c) {
                $this->line("  - {$c['controle']} : {$c['detail']}");
            }
            $this->line('  Détail : php artisan gestok:verifier-protections-base');
            $manquantes[] = 'protections en base';
        }
        // Rôles attendus (seeder et migrations des rôles), dont JournalAudit :
        // un rôle absent n'apparaît pas dans les formulaires des utilisateurs.
        $rolesManquants = $this->rolesManquants();
        if ($rolesManquants === null) {
            $this->warn('Rôles : vérification impossible (table des rôles inaccessible).');
        } elseif ($rolesManquants !== []) {
            // Avertissement : sans effet sur les états et le stock, mais un rôle
            // absent ne peut pas être attribué (formulaires des utilisateurs).
            $this->warn('Rôles absents : '.implode(', ', $rolesManquants).' (appliquer les migrations puis le seeder RolesAndPermissionsSeeder).');
        } else {
            $this->info('Rôles : tous présents ('.count(self::ROLES).').');
        }

        if ($manquantes !== []) {
            $this->error('Prérequis manquants : '.implode(', ', array_unique($manquantes)).'. Les états et opérations de stock ne sont pas garantis.');

            return self::FAILURE;
        }
        $this->info('Tous les prérequis des états sont présents (PHP '.PHP_VERSION.').');

        return self::SUCCESS;
    }

    /** Migrations du projet non encore appliquées ; null si le statut est illisible. */
    /** Rôles créés par le seeder et les migrations des rôles. */
    public const ROLES = ['SuperAdmin', 'Admin', 'Gestionnaire', 'Demandeur', 'ValidateurDemande', 'ValidateurCommande',
        'Superieur', 'Consultant', 'ControleurStock', 'ValidateurInventaire', 'JournalAudit',
        'ExploitantSauvegarde', 'ApprobateurRestauration'];

    /** @return list<string>|null rôles absents, ou null si la vérification est impossible */
    private function rolesManquants(): ?array
    {
        try {
            $presents = \Spatie\Permission\Models\Role::pluck('name')->all();
        } catch (\Throwable) {
            return null;
        }

        return array_values(array_diff(self::ROLES, $presents));
    }

    private function migrationsEnAttente(): ?array
    {
        try {
            $migrator = app('migrator');
            if (! $migrator->repositoryExists()) {
                return null;
            }
            $fichiers = $migrator->getMigrationFiles(array_merge($migrator->paths(), [database_path('migrations')]));
            $appliquees = $migrator->getRepository()->getRan();

            return array_values(array_diff(array_keys($fichiers), $appliquees));
        } catch (\Throwable $e) {
            return null;
        }
    }
}

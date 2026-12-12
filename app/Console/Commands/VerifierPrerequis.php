<?php

namespace App\Console\Commands;

use App\Etats\Classement;
use Illuminate\Console\Command;

/**
 * R-01 : contrôle explicite, avant mise en production, des extensions PHP
 * dont dépendent les états PDF et Excel. Code retour non nul si une extension
 * requise manque (utilisable dans une procédure de déploiement).
 */
class VerifierPrerequis extends Command
{
    protected $signature = 'gestok:verifier-prerequis';

    protected $description = 'Vérifie les extensions PHP requises par GESTOK (états PDF et Excel)';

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
        if ($manquantes !== []) {
            $this->error('Prérequis manquants : '.implode(', ', array_unique($manquantes)).'. Les états ne peuvent pas être produits.');

            return self::FAILURE;
        }
        $this->info('Tous les prérequis des états sont présents (PHP '.PHP_VERSION.').');

        return self::SUCCESS;
    }
}

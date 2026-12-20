<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Diagnostic des horodatages, en LECTURE SEULE (aucune écriture).
 *
 * Pour chaque colonne de date du domaine : type SQL réel comparé au type
 * attendu (date seule par décision, ou date et heure), nombre de valeurs
 * renseignées et, pour une colonne date-heure, nombre de valeurs à
 * 00:00:00 exactement (indice d'une colonne qui a été de type DATE ou d'une
 * saisie sans heure). Rappelle aussi le fuseau de l'application et celui de
 * la base.
 *
 * Code de sortie 1 si une colonne censée contenir une heure est de type DATE
 * (l'heure de l'opération y serait perdue à l'écriture) : à corriger par une
 * opération planifiée et validée, jamais automatiquement.
 */
class DiagnosticHorodatage extends Command
{
    protected $signature = 'gestok:diagnostic-horodatage';

    protected $description = 'Types et contenus des colonnes de dates et d’horodatages (lecture seule)';

    /** table => [colonne => 'heure' (date et heure attendues) | 'date' (date seule par décision)] */
    public const COLONNES = [
        'demandes' => ['date' => 'date', 'date_livraison' => 'date', 'date_validation_superieur' => 'heure',
            'date_validation_gestionnaire' => 'heure', 'date_validation_finale' => 'heure', 'date_reception' => 'heure'],
        'commandes' => ['date' => 'date', 'date_livraison' => 'date', 'soumise_le' => 'heure', 'validee_le' => 'heure'],
        'receptions_commandes' => ['date_reception' => 'date', 'created_at' => 'heure'],
        'mouvement_stocks' => ['date_mouvement' => 'date', 'created_at' => 'heure'],
        'inventaires' => ['date_debut' => 'date', 'date_fin' => 'date', 'comptage_demarre_le' => 'heure',
            'soumis_le' => 'heure', 'valide_le' => 'heure', 'abandonne_le' => 'heure'],
        'inventaire_lignes' => ['compte_le' => 'heure'],
        'historique_demandes' => ['created_at' => 'heure'],
        'historique_commandes' => ['created_at' => 'heure'],
        'historique_inventaires' => ['created_at' => 'heure'],
        'historique_comptes' => ['created_at' => 'heure'],
        'historique_referentiels' => ['created_at' => 'heure'],
        'historique_roles' => ['created_at' => 'heure'],
        'notifications' => ['created_at' => 'heure', 'read_at' => 'heure'],
        'users' => ['desactive_le' => 'heure'],
    ];

    public function handle(): int
    {
        $types = collect(DB::select(
            'SELECT TABLE_NAME AS t, COLUMN_NAME AS c, DATA_TYPE AS d FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE()'
        ))->mapWithKeys(fn ($r) => [$r->t.'.'.$r->c => strtolower($r->d)]);

        $this->line('Fuseau de l’application : '.config('app.timezone').' ; fuseau de la base : '
            .(DB::selectOne('SELECT @@session.time_zone AS z')->z ?? '?'));

        $lignes = [];
        $anomalies = 0;
        foreach (self::COLONNES as $table => $colonnes) {
            foreach ($colonnes as $colonne => $attendu) {
                $type = $types[$table.'.'.$colonne] ?? null;
                if ($type === null) {
                    $lignes[] = [$table, $colonne, $attendu === 'heure' ? 'date et heure' : 'date seule', 'absente', '—', '—', 'à vérifier'];

                    continue;
                }
                $avecHeure = in_array($type, ['datetime', 'timestamp'], true);
                $renseignees = DB::table($table)->whereNotNull($colonne)->count();
                $minuit = $avecHeure ? DB::table($table)->whereNotNull($colonne)->whereRaw("TIME(`{$colonne}`) = '00:00:00'")->count() : null;
                $conforme = $attendu === 'heure' ? $avecHeure : ! $avecHeure || $type === 'date';
                if ($attendu === 'heure' && ! $avecHeure) {
                    $anomalies++;
                }
                $lignes[] = [$table, $colonne, $attendu === 'heure' ? 'date et heure' : 'date seule', $type, $renseignees,
                    $minuit ?? '—', $conforme ? 'conforme' : 'HEURE PERDUE'];
            }
        }

        $this->table(['Table', 'Colonne', 'Attendu', 'Type réel', 'Renseignées', 'À 00:00:00', 'État'], $lignes);

        if ($anomalies > 0) {
            $this->error("{$anomalies} colonne(s) censée(s) contenir une heure sont de type DATE : l’heure des opérations n’y est pas conservée. "
                .'L’affichage utilise alors l’heure du journal de l’opération ; corriger le type par une opération planifiée et validée.');

            return self::FAILURE;
        }
        $this->info('Types conformes.');

        return self::SUCCESS;
    }
}

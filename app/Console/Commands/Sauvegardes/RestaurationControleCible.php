<?php

namespace App\Console\Commands\Sauvegardes;

use App\Sauvegardes\RestaurationBase;
use App\Support\ProtectionsBase;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Commande INTERNE (masquée) : contrôles techniques et métier d'une base
 * restaurée. Lancée par le module dans un processus séparé dont la connexion
 * pointe sur la base cible (compte de restauration).
 *
 * Garde absolue : la base effectivement connectée doit être la base cible
 * annoncée, avec un préfixe du module, et différente de la base active. Si la
 * configuration est en cache (variables d'environnement ignorées), la base
 * effective diffère : la commande s'arrête sans rien contrôler ni modifier.
 */
class RestaurationControleCible extends Command
{
    protected $signature = 'gestok:restauration:controle-cible
        {--base= : Base cible attendue}
        {--reconstituer-declencheurs : Reconstituer les déclencheurs obligatoires (option explicite de la restauration)}';

    protected $description = 'Interne : contrôles d’une base restaurée (lancé par le module de sauvegarde)';

    protected $hidden = true;

    public function handle(): int
    {
        $base = (string) $this->option('base');
        $effective = (string) DB::connection()->getDatabaseName();
        $prefixeValide = preg_match('/^('.RestaurationBase::PREFIXE_RESTAURATION.'|'.RestaurationBase::PREFIXE_ESSAI.')[a-z0-9_]{1,44}$/', $base) === 1;
        $active = (string) (getenv('GESTOK_BASE_ACTIVE') ?: '');
        if (! $prefixeValide || $effective !== $base || ($active !== '' && strcasecmp($active, $base) === 0)) {
            $this->error('Contrôle refusé : la base connectée ('.$effective.') n’est pas la base restaurée attendue ('.$base.'). Configuration en cache ou paramètres invalides.');

            return self::FAILURE;
        }

        $controles = [];
        $anomalies = [];
        $observations = [];
        $critiques = [];
        // Informatif : le résultat décrit la source (fidèlement restaurée), pas la restauration.
        // Critique : défaillance d'un déclencheur obligatoire, la restauration est en échec.
        $ajouter = function (string $controle, bool $conforme, string $detail = '', bool $informatif = false, bool $critique = false) use (&$controles, &$anomalies, &$observations, &$critiques) {
            $controles[] = array_filter(['controle' => $controle, 'conforme' => $conforme, 'detail' => $detail,
                'informatif' => $informatif ?: null, 'critique' => $critique ?: null], fn ($v) => $v !== null);
            if (! $conforme) {
                $texte = $controle.($detail !== '' ? ' : '.$detail : '');
                if ($informatif) {
                    $observations[] = $texte;
                } else {
                    $anomalies[] = $texte;
                    if ($critique) {
                        $critiques[] = $texte;
                    }
                }
            }
        };

        // Reconstitution explicite des déclencheurs obligatoires (propriétaire : compte de restauration).
        if ($this->option('reconstituer-declencheurs')) {
            try {
                ProtectionsBase::installerDeclencheursObligatoires();
                $ajouter('Reconstitution des déclencheurs obligatoires', true, 'propriétaire : '.(string) DB::selectOne('SELECT CURRENT_USER() AS u')->u);
            } catch (Throwable $e) {
                $ajouter('Reconstitution des déclencheurs obligatoires', false, mb_strimwidth($e->getMessage(), 0, 500, '…'), false, true);
            }
        }

        // Protections en base : déclencheurs (présence, contenu, propriétaire) et clés RESTRICT.
        try {
            foreach (ProtectionsBase::verifier() as $c) {
                // Un déclencheur obligatoire absent ou non conforme est une défaillance critique.
                $ajouter($c['controle'], (bool) $c['conforme'], (string) ($c['detail'] ?? ''), false, str_starts_with((string) $c['controle'], 'Déclencheur '));
            }
        } catch (Throwable $e) {
            $ajouter('Protections en base', false, mb_strimwidth($e->getMessage(), 0, 500, '…'), false, true);
        }

        // Fonctionnement réel des déclencheurs : modification et suppression d'un mouvement refusées.
        $this->testerDeclencheurs($ajouter, $base, $active);

        // Commandes de contrôle existantes de GESTOCK.
        foreach (['gestok:verifier-prerequis', 'gestok:verifier-protections-base', 'gestok:continuite', 'gestok:stock:diagnostic-coherence'] as $commande) {
            try {
                $code = Artisan::call($commande);
                $sortie = trim(Artisan::output());
                $ajouter('Commande '.$commande, $code === 0, $code === 0 ? 'code 0' : 'code '.$code.' : '.mb_strimwidth($sortie, 0, 400, '…'), $commande === 'gestok:continuite');
            } catch (Throwable $e) {
                $ajouter('Commande '.$commande, false, mb_strimwidth($e->getMessage(), 0, 400, '…'), $commande === 'gestok:continuite');
            }
        }

        // Séquences : chaque compteur d'auto-incrément dépasse l'identifiant maximal.
        try {
            try {
                DB::statement('SET SESSION information_schema_stats_expiry = 0');
            } catch (Throwable) {
                // MariaDB : variable inexistante, statistiques déjà à jour.
            }
            $ecarts = [];
            foreach (DB::select('SELECT TABLE_NAME AS t, AUTO_INCREMENT AS a FROM information_schema.TABLES WHERE TABLE_SCHEMA = ? AND AUTO_INCREMENT IS NOT NULL', [$base]) as $t) {
                $colonne = DB::selectOne("SELECT COLUMN_NAME AS c FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = ? AND TABLE_NAME = ? AND EXTRA LIKE '%auto_increment%'", [$base, $t->t]);
                if ($colonne === null) {
                    continue;
                }
                $max = (int) DB::selectOne('SELECT COALESCE(MAX(`'.str_replace('`', '``', $colonne->c).'`), 0) AS m FROM `'.str_replace('`', '``', $t->t).'`')->m;
                if ((int) $t->a <= $max) {
                    $ecarts[] = "{$t->t} (compteur {$t->a}, maximum {$max})";
                }
            }
            $ajouter('Séquences (auto-incréments)', $ecarts === [], $ecarts === [] ? 'conformes' : implode(', ', $ecarts));
        } catch (Throwable $e) {
            $ajouter('Séquences (auto-incréments)', false, mb_strimwidth($e->getMessage(), 0, 300, '…'));
        }

        $comptes = [];
        foreach (DB::select('SELECT TABLE_NAME AS t FROM information_schema.TABLES WHERE TABLE_SCHEMA = ? AND TABLE_TYPE = ?', [$base, 'BASE TABLE']) as $t) {
            $comptes[$t->t] = (int) DB::selectOne('SELECT COUNT(*) AS n FROM `'.str_replace('`', '``', $t->t).'`')->n;
        }
        $declencheurs = array_map(fn ($d) => ['nom' => $d->n, 'proprietaire' => $d->p],
            DB::select('SELECT TRIGGER_NAME AS n, DEFINER AS p FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA = ? ORDER BY TRIGGER_NAME', [$base]));

        $this->line(RestaurationBase::MARQUEUR_CONTROLES.json_encode([
            'controles' => $controles, 'anomalies' => $anomalies, 'observations' => $observations, 'critiques' => $critiques, 'comptes' => $comptes, 'declencheurs' => $declencheurs,
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));

        return self::SUCCESS;
    }

    /**
     * Sonde de fonctionnement des déclencheurs : deux instructions sans effet,
     * exécutées sur la seule base restaurée, dans une transaction toujours
     * annulée, et qui DOIVENT être refusées (SQLSTATE 45000). Tout autre
     * résultat est une défaillance critique : la restauration est en échec.
     */
    private function testerDeclencheurs(callable $ajouter, string $base, string $active): void
    {
        // Garde immédiate : la connexion vise la base restaurée attendue, jamais la base active.
        $connectee = (string) DB::connection()->getDatabaseName();
        if ($connectee !== $base || ($active !== '' && strcasecmp($active, $connectee) === 0)
            || preg_match('/^('.RestaurationBase::PREFIXE_RESTAURATION.'|'.RestaurationBase::PREFIXE_ESSAI.')[a-z0-9_]{1,44}$/', $connectee) !== 1) {
            $ajouter('Fonctionnement des déclencheurs de mouvement', false, 'sonde refusée : la base connectée ('.$connectee.') n’est pas la base restaurée', false, true);

            return;
        }
        $id = DB::table('mouvement_stocks')->min('id');
        if ($id === null) {
            // Rien à sonder : « non vérifiable », jamais « conforme ».
            $ajouter('Fonctionnement des déclencheurs de mouvement', false, 'non vérifiable : aucun mouvement dans la base restaurée', true);

            return;
        }
        foreach ([
            'Modification d’un mouvement refusée' => fn () => DB::update('UPDATE mouvement_stocks SET id = id WHERE id = ?', [$id]),
            'Suppression d’un mouvement refusée' => fn () => DB::delete('DELETE FROM mouvement_stocks WHERE id = ?', [$id]),
        ] as $libelle => $operation) {
            DB::beginTransaction();
            try {
                $operation();
                $ajouter($libelle, false, 'l’opération a été acceptée : déclencheur inopérant (opération annulée)', false, true);
            } catch (Throwable $e) {
                // Seul le refus du déclencheur (SIGNAL SQLSTATE 45000) prouve son fonctionnement.
                $parDeclencheur = $e instanceof \Illuminate\Database\QueryException && ($e->errorInfo[0] ?? null) === '45000';
                $ajouter($libelle, $parDeclencheur, $parDeclencheur ? 'refusée par le déclencheur' : 'erreur inattendue : '.mb_strimwidth($e->getMessage(), 0, 300, '…'), false, ! $parDeclencheur);
            } finally {
                DB::rollBack();
            }
        }
    }
}

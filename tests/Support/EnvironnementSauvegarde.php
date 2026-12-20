<?php

namespace Tests\Support;

use App\Sauvegardes\CleSauvegarde;
use App\Sauvegardes\RestaurationBase;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Facades\DB;

/**
 * Environnement ISOLÉ des tests du module de sauvegarde :
 * - stockage et clé dans un répertoire temporaire hors du dépôt (0700/0600) ;
 * - compte technique de restauration dédié, créé sur le serveur de TEST
 *   seulement (base de test isolée exigée), limité aux bases
 *   gestok_restauration_* et gestok_essai_* ;
 * - nettoyage : bases cibles créées par le test et fichiers temporaires.
 *
 * Les opérations d'administration (comptes, bases) passent par une
 * connexion séparée : jamais de DDL sur la connexion du test (transaction
 * de RefreshDatabase préservée).
 */
trait EnvironnementSauvegarde
{
    use ExigeBaseDeTestIsolee;

    protected string $dossierSauvegarde;

    protected string $fichierCle;

    protected static ?string $motDePasseRestauration = null;

    protected const COMPTE_RESTAURATION = 'gestok_restau_test';

    protected function preparerSauvegarde(bool $compteRestauration = true): void
    {
        $this->exigerBaseDeTestIsolee();
        $racine = sys_get_temp_dir().'/gestok-sauvegarde-test-'.bin2hex(random_bytes(6));
        mkdir($racine, 0700);
        mkdir($racine.'/stockage', 0700);
        $this->dossierSauvegarde = $racine.'/stockage';
        $this->fichierCle = $racine.'/cle';
        file_put_contents($this->fichierCle, CleSauvegarde::generer());
        chmod($this->fichierCle, 0600);
        config(['sauvegardes.chemin' => $this->dossierSauvegarde, 'sauvegardes.cle_fichier' => $this->fichierCle, 'sauvegardes.cles_anciennes' => []]);

        $this->beforeApplicationDestroyed(fn () => $this->nettoyerSauvegarde($racine));

        if ($compteRestauration) {
            $this->creerCompteRestauration();
        }
    }

    protected function admin(): ConnectionInterface
    {
        config(['database.connections.gestok_test_admin' => config('database.connections.'.config('database.default'))]);

        return DB::connection('gestok_test_admin');
    }

    protected function estMariaDb(): bool
    {
        return stripos((string) $this->admin()->selectOne('SELECT VERSION() AS v')->v, 'mariadb') !== false;
    }

    protected function creerCompteRestauration(): void
    {
        self::$motDePasseRestauration ??= 'Rt#'.bin2hex(random_bytes(12));
        $a = $this->admin();
        foreach (['localhost', '127.0.0.1'] as $hote) {
            $compte = "'".self::COMPTE_RESTAURATION."'@'{$hote}'";
            $a->unprepared("CREATE USER IF NOT EXISTS {$compte} IDENTIFIED BY '".self::$motDePasseRestauration."'");
            $a->unprepared("ALTER USER {$compte} IDENTIFIED BY '".self::$motDePasseRestauration."'");
            $a->unprepared("GRANT ALL PRIVILEGES ON `gestok\\_restauration\\_%`.* TO {$compte}");
            $a->unprepared("GRANT ALL PRIVILEGES ON `gestok\\_essai\\_%`.* TO {$compte}");
            $a->unprepared("GRANT SELECT ON mysql.user TO {$compte}");
            if (! $this->estMariaDb()) {
                $a->unprepared("GRANT SELECT ON mysql.global_grants TO {$compte}");
            }
        }
        $c = config('database.connections.'.config('database.default'));
        config(['sauvegardes.restauration' => [
            'hote' => $c['host'] ?? '127.0.0.1',
            'port' => $c['port'] ?? 3306,
            'socket' => $c['unix_socket'] ?? '',
            'utilisateur' => self::COMPTE_RESTAURATION,
            'mot_de_passe' => self::$motDePasseRestauration,
        ]]);
        $this->droitProprietaire(false);
        $this->confianceCreateurs(true);
    }

    /**
     * Serveur de TEST jetable avec journalisation binaire (MySQL 8) : la
     * création de déclencheurs sans SUPER exige log_bin_trust_function_creators.
     * Valeur rétablie après le test. Sans effet si la journalisation est inactive.
     */
    protected function confianceCreateurs(bool $active): void
    {
        $a = $this->admin();
        $etat = $a->selectOne('SELECT @@log_bin AS b, @@log_bin_trust_function_creators AS t');
        if ((int) $etat->b !== 1) {
            return;
        }
        static $initiale = null;
        if ($initiale === null) {
            $initiale = (int) $etat->t;
            $this->beforeApplicationDestroyed(function () use (&$initiale) {
                try {
                    $this->admin()->unprepared('SET GLOBAL log_bin_trust_function_creators = '.(int) $initiale);
                } catch (\Throwable) {
                }
                $initiale = null;
            });
        }
        $a->unprepared('SET GLOBAL log_bin_trust_function_creators = '.($active ? 1 : 0));
    }

    /** Droit de créer des déclencheurs pour un autre propriétaire (DEFINER). */
    protected function droitProprietaire(bool $accorder): void
    {
        $a = $this->admin();
        $privileges = $this->estMariaDb() ? ['SET USER'] : ['SET_USER_ID', 'SYSTEM_USER'];
        foreach (['localhost', '127.0.0.1'] as $hote) {
            $compte = "'".self::COMPTE_RESTAURATION."'@'{$hote}'";
            foreach ($privileges as $privilege) {
                try {
                    $a->unprepared($accorder ? "GRANT {$privilege} ON *.* TO {$compte}" : "REVOKE {$privilege} ON *.* FROM {$compte}");
                } catch (\Throwable) {
                    // Révocation d'un droit non accordé : sans effet.
                }
            }
        }
    }

    protected function nettoyerSauvegarde(string $racine): void
    {
        try {
            $a = $this->admin();
            foreach ($a->select("SELECT SCHEMA_NAME AS n FROM information_schema.SCHEMATA WHERE SCHEMA_NAME LIKE 'gestok\\_restauration\\_%' OR SCHEMA_NAME LIKE 'gestok\\_essai\\_%'") as $b) {
                if (preg_match('/^('.RestaurationBase::PREFIXE_RESTAURATION.'|'.RestaurationBase::PREFIXE_ESSAI.')[a-z0-9_]+$/', $b->n)) {
                    $a->unprepared('DROP DATABASE `'.$b->n.'`');
                }
            }
            DB::purge('gestok_test_admin');
        } catch (\Throwable) {
        }
        $this->supprimerArborescence($racine);
    }

    private function supprimerArborescence(string $dossier): void
    {
        if (! is_dir($dossier) || ! str_starts_with($dossier, sys_get_temp_dir().'/gestok-sauvegarde-test-')) {
            return;
        }
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dossier, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST) as $f) {
            $f->isDir() ? @rmdir($f->getPathname()) : @unlink($f->getPathname());
        }
        @rmdir($dossier);
    }

    /** Aucun fichier en clair (dump SQL) dans le stockage. */
    protected function assertAucunSqlEnClair(): void
    {
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->dossierSauvegarde, \FilesystemIterator::SKIP_DOTS)) as $f) {
            $contenu = (string) file_get_contents($f->getPathname());
            $this->assertStringNotContainsString('CREATE TABLE', $contenu, $f->getFilename().' contient du SQL en clair');
            $this->assertStringNotContainsString('INSERT INTO', $contenu, $f->getFilename().' contient du SQL en clair');
        }
    }
}

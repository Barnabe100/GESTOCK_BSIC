<?php

namespace App\Sauvegardes;

use Illuminate\Database\ConnectionInterface;

/**
 * Moteur de base (MySQL ou MariaDB), outils clients et options.
 *
 * - Le moteur et sa version sont DÉTECTÉS à l'exécution, sur la connexion
 *   utilisée : rien n'est supposé sur la production.
 * - Le client doit être de la même famille que le serveur et d'une version
 *   au moins égale (versions majeures) ; sinon l'opération est refusée.
 * - Les identifiants sont transmis par un fichier temporaire
 *   --defaults-extra-file (droits 0600, supprimé aussitôt), jamais dans la
 *   ligne de commande (visible par les autres processus).
 */
final class MoteurBase
{
    public const MARIADB = 'mariadb';
    public const MYSQL = 'mysql';

    /** Nom de base accepté (évite toute injection d'option ou de caractère spécial). */
    public const MOTIF_NOM_BASE = '/^[A-Za-z0-9_]{1,64}$/';

    /** @return array{famille: string, version: string, majeure: string, texte: string} */
    public static function detecter(ConnectionInterface $connexion): array
    {
        $ligne = $connexion->selectOne('SELECT VERSION() AS v, @@version_comment AS c');
        $texte = trim(($ligne->v ?? '').' '.($ligne->c ?? ''));
        $famille = stripos($texte, 'mariadb') !== false ? self::MARIADB : self::MYSQL;
        $version = preg_match('/^(\d+\.\d+(?:\.\d+)?)/', (string) ($ligne->v ?? ''), $m) ? $m[1] : '0';

        return ['famille' => $famille, 'version' => $version, 'majeure' => self::majeure($famille, $version), 'texte' => $texte];
    }

    public static function majeure(string $famille, string $version): string
    {
        $parties = explode('.', $version);

        // MariaDB : « 10.11 », « 11.4 » ; MySQL : « 8 » (8.0 et 8.4 restent compatibles à l'import).
        return $famille === self::MARIADB ? ($parties[0].'.'.($parties[1] ?? '0')) : $parties[0];
    }

    /** Chemin de l'outil (configuré, sinon détecté dans le PATH selon la famille). */
    public static function outil(string $type, string $famille): string
    {
        $configure = (string) config("sauvegardes.outils.{$type}");
        if ($configure !== '') {
            return $configure;
        }
        $candidats = match ([$type, $famille]) {
            ['dump', self::MARIADB] => ['mariadb-dump', 'mysqldump'],
            ['client', self::MARIADB] => ['mariadb', 'mysql'],
            ['dump', self::MYSQL] => ['mysqldump'],
            default => ['mysql'],
        };
        foreach ($candidats as $nom) {
            foreach (explode(PATH_SEPARATOR, (string) getenv('PATH') ?: '/usr/bin:/bin') as $dossier) {
                $chemin = rtrim($dossier, '/').'/'.$nom;
                if (is_file($chemin) && is_executable($chemin)) {
                    return $chemin;
                }
            }
        }

        throw new SauvegardeException("Outil {$type} introuvable pour {$famille} (".implode(', ', $candidats).') : installer le client de la base ou renseigner GESTOK_SAUVEGARDE_OUTIL_'.strtoupper($type).'.');
    }

    /** @return array{famille: string, version: string, majeure: string, texte: string} */
    public static function versionOutil(string $chemin): array
    {
        $texte = '';
        $resultat = ProcessusExterne::executer([$chemin, '--version'], null, function (string $b) use (&$texte) {
            $texte .= $b;
        }, 30);
        if ($resultat['code'] !== 0) {
            throw new SauvegardeException('Outil inutilisable ('.basename($chemin).' --version a échoué).');
        }
        $texte = trim($texte);
        $famille = stripos($texte, 'mariadb') !== false ? self::MARIADB : self::MYSQL;
        // MariaDB : « Distrib 10.11.14-MariaDB » ; MySQL : « Ver 8.0.33 ».
        if (preg_match('/Distrib (\d+\.\d+\.\d+)/', $texte, $m) || preg_match('/Ver (\d+\.\d+\.\d+)/', $texte, $m)) {
            $version = $m[1];
        } else {
            $version = '0';
        }

        return ['famille' => $famille, 'version' => $version, 'majeure' => self::majeure($famille, $version), 'texte' => $texte];
    }

    /** Refuse un outil d'une autre famille, ou plus ancien que le serveur. */
    public static function exigerCompatible(array $outil, array $serveur, string $usage): void
    {
        if ($outil['famille'] !== $serveur['famille']) {
            throw new SauvegardeException("Outil {$usage} incompatible : client {$outil['famille']} {$outil['version']} pour un serveur {$serveur['famille']} {$serveur['version']}. Utiliser le client de la même famille que le serveur.");
        }
        if (version_compare($outil['majeure'], $serveur['majeure'], '<')) {
            throw new SauvegardeException("Outil {$usage} trop ancien : client {$outil['version']} pour un serveur {$serveur['version']}.");
        }
    }

    /** @return list<string> options du dump (sans identifiants ni nom de base) */
    public static function optionsDump(string $famille, bool $routines, bool $evenements): array
    {
        $options = [
            '--single-transaction', '--quick', '--triggers', '--hex-blob',
            '--default-character-set=utf8mb4', '--no-tablespaces',
            $routines ? '--routines' : '--skip-routines',
            $evenements ? '--events' : '--skip-events',
        ];
        if ($famille === self::MYSQL) {
            $options[] = '--set-gtid-purged=OFF';
        }

        return $options;
    }

    public static function exigerNomBase(string $nom): void
    {
        if (! preg_match(self::MOTIF_NOM_BASE, $nom)) {
            throw new SauvegardeException('Nom de base refusé : seuls les lettres, chiffres et « _ » sont acceptés (64 caractères au plus).');
        }
    }

    /**
     * Fichier d'identifiants temporaire (0600) dans le répertoire protégé.
     *
     * @param  array{utilisateur: ?string, mot_de_passe: ?string, hote: ?string, port: mixed, socket: ?string}  $compte
     */
    public static function fichierIdentifiants(string $dossier, array $compte): string
    {
        $utilisateur = (string) ($compte['utilisateur'] ?? '');
        $motDePasse = (string) ($compte['mot_de_passe'] ?? '');
        if ($utilisateur === '') {
            throw new SauvegardeException('Compte de base de données non configuré.');
        }
        foreach ([$utilisateur, $motDePasse, (string) ($compte['hote'] ?? ''), (string) ($compte['socket'] ?? '')] as $valeur) {
            if (preg_match('/[\r\n\0]/', $valeur)) {
                throw new SauvegardeException('Identifiants de base de données invalides (caractère de contrôle).');
            }
        }
        $echapper = fn (string $v) => '"'.addcslashes($v, "\\\"").'"';
        $lignes = ['[client]', 'user='.$echapper($utilisateur), 'password='.$echapper($motDePasse)];
        if ((string) ($compte['socket'] ?? '') !== '') {
            $lignes[] = 'socket='.$echapper((string) $compte['socket']);
        } else {
            $lignes[] = 'host='.$echapper((string) ($compte['hote'] ?? '127.0.0.1'));
            $lignes[] = 'port='.(int) ($compte['port'] ?? 3306);
        }

        $chemin = $dossier.'/identifiants-'.bin2hex(random_bytes(8)).'.cnf';
        $ancien = umask(0077);
        try {
            $f = fopen($chemin, 'xb');
            if ($f === false) {
                throw new SauvegardeException('Impossible de créer le fichier temporaire d’identifiants.');
            }
            fwrite($f, implode("\n", $lignes)."\n");
            fclose($f);
            chmod($chemin, 0600);
        } finally {
            umask($ancien);
        }

        return $chemin;
    }

    /** Compte de la connexion de l'application (sauvegarde). */
    public static function compteApplication(): array
    {
        $c = config('database.connections.'.config('database.default'));

        return [
            'utilisateur' => $c['username'] ?? null,
            'mot_de_passe' => $c['password'] ?? null,
            'hote' => $c['host'] ?? '127.0.0.1',
            'port' => $c['port'] ?? 3306,
            'socket' => $c['unix_socket'] ?? '',
            'base' => $c['database'] ?? null,
        ];
    }

    /** Compte technique dédié à la restauration (obligatoire, distinct de celui de l'application). */
    public static function compteRestauration(): array
    {
        $r = (array) config('sauvegardes.restauration');
        $utilisateur = (string) ($r['utilisateur'] ?? '');
        if ($utilisateur === '') {
            throw new SauvegardeException('Compte technique de restauration non configuré (GESTOK_RESTAURATION_DB_USERNAME) : restauration impossible.');
        }
        if (strcasecmp($utilisateur, (string) (self::compteApplication()['utilisateur'] ?? '')) === 0) {
            throw new SauvegardeException('Le compte de restauration doit être un compte technique DÉDIÉ, distinct du compte de l’application.');
        }

        return [
            'utilisateur' => $utilisateur,
            'mot_de_passe' => $r['mot_de_passe'] ?? '',
            'hote' => $r['hote'] ?? '127.0.0.1',
            'port' => $r['port'] ?? 3306,
            'socket' => $r['socket'] ?? '',
        ];
    }
}

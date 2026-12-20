<?php

namespace App\Sauvegardes;

use App\Models\SauvegardeParametres;

/**
 * Stockage LOCAL des archives, sur le même disque que le serveur GESTOCK.
 * Ce stockage ne protège PAS contre la panne de ce disque ni contre la
 * compromission du serveur : le déplacement des archives vers un autre
 * support relève de l'administrateur.
 *
 * Organisation :
 *   <chemin>/archives/<ulid>.gsk             archive chiffrée
 *   <chemin>/archives/<ulid>.manifeste.json  manifeste authentifié
 *   <chemin>/.tmp/                           fichiers en cours d'écriture (chiffrés)
 *   <chemin>/.verrou                         verrou exclusif des opérations
 */
final class StockageSauvegardes
{
    public const MOTIF_ULID = '/^[0-9a-z]{26}$/';

    private string $racine;

    public function __construct(?string $chemin = null)
    {
        $this->racine = self::valider($chemin ?? (string) config('sauvegardes.chemin'));
    }

    /** Contrôle du chemin configuré ; refuse tout emplacement dangereux. */
    public static function valider(?string $chemin): string
    {
        $chemin = trim((string) $chemin);
        if ($chemin === '') {
            throw new SauvegardeException('Stockage des sauvegardes non configuré (GESTOK_SAUVEGARDE_CHEMIN) : aucune sauvegarde n’est possible.');
        }
        if (! str_starts_with($chemin, '/')) {
            throw new SauvegardeException('Le stockage des sauvegardes doit être un chemin absolu.');
        }
        clearstatcache(true, $chemin);
        $reel = realpath($chemin);
        if ($reel === false || ! is_dir($reel)) {
            throw new SauvegardeException('Le répertoire de stockage n’existe pas : '.$chemin.' (à créer par l’administrateur, droits 0700).');
        }
        if ($reel === '/') {
            throw new SauvegardeException('Emplacement de stockage refusé : racine du système.');
        }
        foreach (['application' => base_path(), 'public' => public_path()] as $nom => $interdit) {
            $interditReel = realpath($interdit);
            if ($interditReel !== false && (str_starts_with($reel.'/', rtrim($interditReel, '/').'/') || str_starts_with(rtrim($interditReel, '/').'/', $reel.'/'))) {
                throw new SauvegardeException("Emplacement de stockage refusé : il se trouve dans (ou contient) le répertoire {$nom} de GESTOCK.");
            }
        }
        for ($dossier = $reel; $dossier !== '/' && $dossier !== ''; $dossier = dirname($dossier)) {
            if (is_dir($dossier.'/.git')) {
                throw new SauvegardeException('Emplacement de stockage refusé : il se trouve dans un dépôt Git.');
            }
        }
        $droits = fileperms($reel) & 0777;
        if (($droits & 0077) !== 0) {
            throw new SauvegardeException(sprintf('Répertoire de stockage trop permissif (%o) : droits 0700 exigés.', $droits));
        }
        if (! is_writable($reel)) {
            throw new SauvegardeException('Répertoire de stockage non accessible en écriture par le processus GESTOCK.');
        }

        return $reel;
    }

    public function racine(): string
    {
        return $this->racine;
    }

    public function archives(): string
    {
        return $this->sousDossier('archives');
    }

    public function temporaire(): string
    {
        return $this->sousDossier('.tmp');
    }

    private function sousDossier(string $nom): string
    {
        $dossier = $this->racine.'/'.$nom;
        if (! is_dir($dossier)) {
            $ancien = umask(0077);
            try {
                if (! @mkdir($dossier, 0700) && ! is_dir($dossier)) {
                    throw new SauvegardeException("Création du répertoire {$nom} impossible dans le stockage.");
                }
            } finally {
                umask($ancien);
            }
        }

        return $dossier;
    }

    public function cheminArchive(string $ulid): string
    {
        $this->exigerUlid($ulid);

        return $this->archives().'/'.$ulid.'.gsk';
    }

    public function cheminManifeste(string $ulid): string
    {
        $this->exigerUlid($ulid);

        return $this->archives().'/'.$ulid.'.manifeste.json';
    }

    /** Aucun chemin ne se construit à partir d'une saisie libre. */
    public function exigerUlid(string $ulid): void
    {
        if (! preg_match(self::MOTIF_ULID, $ulid)) {
            throw new SauvegardeException('Identifiant de sauvegarde invalide.');
        }
    }

    /** @return array{libre: int, total: int, utilise: int, nombre: int} */
    public function espace(): array
    {
        $utilise = 0;
        $nombre = 0;
        foreach (glob($this->archives().'/*.gsk') ?: [] as $f) {
            $utilise += (int) @filesize($f);
            $nombre++;
        }

        return [
            'libre' => (int) (@disk_free_space($this->racine) ?: 0),
            'total' => (int) (@disk_total_space($this->racine) ?: 0),
            'utilise' => $utilise,
            'nombre' => $nombre,
        ];
    }

    /** Refuse l'opération si l'espace libre restant passerait sous le seuil d'alerte. */
    public function exigerEspace(int $besoin, SauvegardeParametres $parametres): void
    {
        $libre = $this->espace()['libre'];
        $seuil = $parametres->seuil_alerte_mo * 1048576;
        if ($libre - $besoin < $seuil) {
            throw new SauvegardeException(sprintf(
                'Espace disque insuffisant : %s libres, %s estimés pour l’opération, seuil minimal %s.',
                self::lisible($libre), self::lisible($besoin), self::lisible($seuil)
            ));
        }
    }

    /** Verrou exclusif non bloquant : une seule opération à la fois. */
    public function verrouiller(): Verrou
    {
        return Verrou::prendre($this->racine.'/.verrou');
    }

    /** Fichiers temporaires abandonnés (interruption) : supprimés. */
    public function nettoyerTemporaires(): int
    {
        $n = 0;
        foreach (glob($this->temporaire().'/*') ?: [] as $f) {
            if (is_file($f) && @unlink($f)) {
                $n++;
            }
        }

        return $n;
    }

    public static function lisible(int $octets): string
    {
        $unites = ['o', 'Ko', 'Mo', 'Go', 'To'];
        $i = 0;
        $valeur = (float) max(0, $octets);
        while ($valeur >= 1024 && $i < count($unites) - 1) {
            $valeur /= 1024;
            $i++;
        }

        return number_format($valeur, $i === 0 ? 0 : 1, ',', ' ').' '.$unites[$i];
    }
}

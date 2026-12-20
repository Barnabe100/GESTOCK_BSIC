<?php

namespace App\Sauvegardes;

use Generator;

/**
 * Format d'archive GESTOCK (version 1), produit et lu EN FLUX : aucun dump
 * SQL en clair n'est jamais écrit sur le disque.
 *
 *   en-tête : "GESTOKSV" (8) | version (1) | identifiant de clé (16, ASCII)
 *             | en-tête secretstream (24)
 *   trames  : longueur big-endian (4) | bloc chiffré (secretstream
 *             XChaCha20-Poly1305), la dernière portant l'étiquette FINAL.
 *
 * Le contenu des blocs est le flux gzip du dump. Toute altération, toute
 * troncature (absence de la trame FINAL) ou tout ajout après elle est
 * détecté au déchiffrement. L'empreinte SHA-256 du fichier complet est
 * calculée pendant l'écriture.
 */
final class ArchiveChiffree
{
    public const MAGIE = 'GESTOKSV';
    public const VERSION = 1;
    public const BLOC = 1048576; // 1 Mio de flux compressé par trame
    public const TAILLE_ENTETE = 8 + 1 + 16 + SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_HEADERBYTES;
    public const TRAME_MAX = self::BLOC + SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_ABYTES;

    /* ------------------------------------------------------------------
     | Écriture
     * ------------------------------------------------------------------ */

    /** @var resource */
    private $fichier;

    private string $etat;

    private $compression;

    private $empreinte;

    private string $tampon = '';

    private int $taille = 0;

    private bool $terminee = false;

    /** @param resource $fichier flux ouvert en écriture (fichier temporaire) */
    public function __construct($fichier, CleSauvegarde $cle)
    {
        $this->fichier = $fichier;
        $this->empreinte = hash_init('sha256');
        $this->compression = deflate_init(ZLIB_ENCODING_GZIP, ['level' => 6]);
        [$this->etat, $entete] = sodium_crypto_secretstream_xchacha20poly1305_init_push($cle->chiffrement());
        $this->ecrireOctets(self::MAGIE.chr(self::VERSION).$cle->identifiant.$entete);
    }

    /** Ajoute des données en clair (flux du dump) : compressées puis chiffrées. */
    public function ecrire(string $donnees): void
    {
        if ($donnees === '') {
            return;
        }
        $compresse = deflate_add($this->compression, $donnees, ZLIB_NO_FLUSH);
        if ($compresse === false) {
            throw new SauvegardeException('Échec de la compression du flux de sauvegarde.');
        }
        $this->tampon .= $compresse;
        while (strlen($this->tampon) >= self::BLOC) {
            $this->trame(substr($this->tampon, 0, self::BLOC), SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_TAG_MESSAGE);
            $this->tampon = substr($this->tampon, self::BLOC);
        }
    }

    /** @return array{taille: int, sha256: string} */
    public function terminer(): array
    {
        $fin = deflate_add($this->compression, '', ZLIB_FINISH);
        if ($fin === false) {
            throw new SauvegardeException('Échec de la finalisation de la compression.');
        }
        $this->tampon .= $fin;
        while (strlen($this->tampon) > self::BLOC) {
            $this->trame(substr($this->tampon, 0, self::BLOC), SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_TAG_MESSAGE);
            $this->tampon = substr($this->tampon, self::BLOC);
        }
        $this->trame($this->tampon, SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_TAG_FINAL);
        $this->tampon = '';
        $this->terminee = true;
        sodium_memzero($this->etat);

        return ['taille' => $this->taille, 'sha256' => hash_final($this->empreinte)];
    }

    private function trame(string $clair, int $etiquette): void
    {
        $chiffre = sodium_crypto_secretstream_xchacha20poly1305_push($this->etat, $clair, '', $etiquette);
        $this->ecrireOctets(pack('N', strlen($chiffre)).$chiffre);
    }

    private function ecrireOctets(string $octets): void
    {
        $reste = $octets;
        while ($reste !== '') {
            $ecrits = @fwrite($this->fichier, $reste);
            if ($ecrits === false || $ecrits === 0) {
                throw new SauvegardeException('Écriture de l’archive impossible (espace disque insuffisant ou droits incorrects).');
            }
            $reste = substr($reste, $ecrits);
        }
        hash_update($this->empreinte, $octets);
        $this->taille += strlen($octets);
    }

    /* ------------------------------------------------------------------
     | Lecture
     * ------------------------------------------------------------------ */

    /** Identifiant de clé et version lus dans l'en-tête, sans déchiffrer. */
    public static function lireEntete(string $chemin): array
    {
        $f = @fopen($chemin, 'rb');
        if ($f === false) {
            throw new IntegriteException('Archive illisible : '.basename($chemin));
        }
        try {
            $entete = self::lireExactement($f, self::TAILLE_ENTETE);
        } finally {
            fclose($f);
        }

        return self::analyserEntete($entete);
    }

    /**
     * Flux en clair (le dump SQL), bloc par bloc, sans écriture disque.
     * Lève IntegriteException à la moindre altération ou troncature.
     *
     * @return Generator<int, string>
     */
    public static function lire(string $chemin): Generator
    {
        $f = @fopen($chemin, 'rb');
        if ($f === false) {
            throw new IntegriteException('Archive illisible : '.basename($chemin));
        }
        try {
            $entete = self::analyserEntete(self::lireExactement($f, self::TAILLE_ENTETE));
            $cle = CleSauvegarde::pourIdentifiant($entete['cle_id']);
            $etat = sodium_crypto_secretstream_xchacha20poly1305_init_pull($entete['secretstream'], $cle->chiffrement());
            $decompression = inflate_init(ZLIB_ENCODING_GZIP);
            $finale = false;

            while (! $finale) {
                $longueur = fread($f, 4);
                if ($longueur === '' || $longueur === false || feof($f) && strlen($longueur) < 4) {
                    throw new IntegriteException('Archive tronquée : la fin authentifiée de l’archive est absente.');
                }
                if (strlen($longueur) !== 4) {
                    throw new IntegriteException('Archive tronquée.');
                }
                $n = unpack('N', $longueur)[1];
                if ($n < SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_ABYTES || $n > self::TRAME_MAX) {
                    throw new IntegriteException('Archive altérée : longueur de trame invalide.');
                }
                $chiffre = self::lireExactement($f, $n);
                $resultat = sodium_crypto_secretstream_xchacha20poly1305_pull($etat, $chiffre);
                if ($resultat === false) {
                    throw new IntegriteException('Archive altérée ou clé incorrecte : authentification d’un bloc impossible.');
                }
                [$compresse, $etiquette] = $resultat;
                $finale = $etiquette === SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_TAG_FINAL;
                $clair = self::decompresser($decompression, $compresse, $finale ? ZLIB_FINISH : ZLIB_SYNC_FLUSH);
                if ($clair !== '') {
                    yield $clair;
                }
            }

            if (fread($f, 1) !== '') {
                throw new IntegriteException('Archive altérée : données présentes après la fin authentifiée.');
            }
            if (inflate_get_status($decompression) !== ZLIB_STREAM_END) {
                throw new IntegriteException('Flux compressé incomplet : décompression impossible jusqu’à son terme.');
            }
        } finally {
            fclose($f);
        }
    }

    private static function decompresser($contexte, string $donnees, int $mode): string
    {
        set_error_handler(fn () => true);
        try {
            $clair = inflate_add($contexte, $donnees, $mode);
        } finally {
            restore_error_handler();
        }
        if ($clair === false) {
            throw new IntegriteException('Données impossibles à décompresser (flux gzip invalide).');
        }

        return $clair;
    }

    private static function analyserEntete(string $entete): array
    {
        if (substr($entete, 0, 8) !== self::MAGIE) {
            throw new IntegriteException('Fichier non reconnu : ce n’est pas une archive de sauvegarde GESTOCK.');
        }
        $version = ord($entete[8]);
        if ($version !== self::VERSION) {
            throw new IntegriteException("Version d'archive non prise en charge : {$version}.");
        }
        $cleId = substr($entete, 9, 16);
        if (! preg_match('/^[0-9a-f]{16}$/', $cleId)) {
            throw new IntegriteException('En-tête d’archive altéré (identifiant de clé invalide).');
        }

        return ['version' => $version, 'cle_id' => $cleId, 'secretstream' => substr($entete, 25)];
    }

    /** @param resource $f */
    private static function lireExactement($f, int $n): string
    {
        $donnees = '';
        while (strlen($donnees) < $n) {
            $morceau = fread($f, $n - strlen($donnees));
            if ($morceau === false || $morceau === '') {
                throw new IntegriteException('Archive tronquée.');
            }
            $donnees .= $morceau;
        }

        return $donnees;
    }
}

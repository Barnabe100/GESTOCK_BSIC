<?php

namespace App\Sauvegardes;

/**
 * Clé de chiffrement des sauvegardes (mécanisme technique, sans gestion
 * fonctionnelle) :
 * - une clé maîtresse de 32 octets, encodée en base64 dans un fichier hors
 *   de l'application, lisible par son seul propriétaire (0400 ou 0600) ;
 * - deux sous-clés dérivées (sodium_crypto_kdf) : chiffrement des archives
 *   et authentification des manifestes ;
 * - un identifiant public (non secret) inscrit dans chaque archive et
 *   manifeste, pour retrouver la clé lors d'un déchiffrement après rotation.
 *
 * Perdre la clé rend TOUTES les archives qu'elle protège illisibles.
 * La clé n'apparaît jamais dans un journal, un manifeste ou un message.
 */
final class CleSauvegarde
{
    public const TAILLE = SODIUM_CRYPTO_KDF_KEYBYTES; // 32 octets

    private const CONTEXTE_CHIFFREMENT = 'GSKCHIFF';
    private const CONTEXTE_AUTHENTIFICATION = 'GSKMANIF';

    private function __construct(private readonly string $maitre, public readonly string $identifiant)
    {
    }

    /** Clé active (chiffrement des nouvelles archives). */
    public static function active(): self
    {
        $chemin = (string) config('sauvegardes.cle_fichier');
        if ($chemin === '') {
            throw new SauvegardeException('Clé de chiffrement non configurée (GESTOK_SAUVEGARDE_CLE_FICHIER) : aucune sauvegarde ne peut être produite ni lue.');
        }

        return self::depuisFichier($chemin);
    }

    /** Clé correspondant à un identifiant : active ou ancienne. */
    public static function pourIdentifiant(string $identifiant): self
    {
        foreach (self::trousseau() as $cle) {
            if (hash_equals($cle->identifiant, $identifiant)) {
                return $cle;
            }
        }

        throw new SauvegardeException("Clé de chiffrement introuvable pour l'identifiant {$identifiant} : l'archive ne peut pas être lue sans cette clé.");
    }

    /** @return list<self> clé active, puis clés anciennes configurées */
    public static function trousseau(): array
    {
        $cles = [self::active()];
        foreach ((array) config('sauvegardes.cles_anciennes', []) as $chemin) {
            $cles[] = self::depuisFichier((string) $chemin);
        }

        return $cles;
    }

    public static function depuisFichier(string $chemin): self
    {
        if (! str_starts_with($chemin, '/')) {
            throw new SauvegardeException('Le fichier de clé doit être désigné par un chemin absolu.');
        }
        clearstatcache(true, $chemin);
        if (! is_file($chemin) || ! is_readable($chemin)) {
            throw new SauvegardeException('Fichier de clé de chiffrement absent ou illisible : '.$chemin);
        }
        $droits = fileperms($chemin) & 0777;
        if (($droits & 0077) !== 0) {
            throw new SauvegardeException(sprintf('Fichier de clé trop permissif (%o) : seuls les droits 0400 ou 0600 sont acceptés.', $droits));
        }
        $base = realpath(base_path());
        $reel = realpath($chemin);
        if ($base !== false && $reel !== false && str_starts_with($reel.'/', rtrim($base, '/').'/')) {
            throw new SauvegardeException('Le fichier de clé ne doit pas se trouver dans le répertoire de l’application.');
        }

        $brut = base64_decode(trim((string) file_get_contents($chemin)), true);

        return self::depuisOctets($brut === false ? '' : $brut);
    }

    public static function depuisOctets(string $maitre): self
    {
        if (strlen($maitre) !== self::TAILLE) {
            throw new SauvegardeException('Clé de chiffrement invalide : 32 octets attendus (base64).');
        }

        return new self($maitre, substr(hash_hmac('sha256', 'gestok-sauvegarde-identifiant', $maitre), 0, 16));
    }

    /** Clé aléatoire encodée en base64 (installation, tests). */
    public static function generer(): string
    {
        return base64_encode(random_bytes(self::TAILLE));
    }

    public function chiffrement(): string
    {
        return sodium_crypto_kdf_derive_from_key(SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_KEYBYTES, 1, self::CONTEXTE_CHIFFREMENT, $this->maitre);
    }

    public function authentification(): string
    {
        return sodium_crypto_kdf_derive_from_key(32, 2, self::CONTEXTE_AUTHENTIFICATION, $this->maitre);
    }

    public function __debugInfo(): array
    {
        return ['identifiant' => $this->identifiant];
    }

    public function __serialize(): array
    {
        throw new \LogicException('Une clé de sauvegarde ne se sérialise pas.');
    }
}

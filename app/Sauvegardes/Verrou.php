<?php

namespace App\Sauvegardes;

/**
 * Verrou exclusif du stockage (flock) : empêche deux opérations
 * simultanées (sauvegarde, vérification, purge, restauration), y compris
 * lancées depuis des processus différents. Libéré automatiquement si le
 * processus s'arrête.
 */
final class Verrou
{
    /** @param resource $fichier */
    private function __construct(private $fichier)
    {
    }

    public static function prendre(string $chemin): self
    {
        $ancien = umask(0077);
        try {
            $f = @fopen($chemin, 'c');
        } finally {
            umask($ancien);
        }
        if ($f === false) {
            throw new SauvegardeException('Verrou du stockage impossible à créer.');
        }
        if (! flock($f, LOCK_EX | LOCK_NB)) {
            fclose($f);
            throw new VerrouOccupeException('Une autre opération de sauvegarde ou de restauration est déjà en cours : réessayer plus tard.');
        }

        return new self($f);
    }

    public function liberer(): void
    {
        if (is_resource($this->fichier)) {
            flock($this->fichier, LOCK_UN);
            fclose($this->fichier);
        }
    }

    public function __destruct()
    {
        $this->liberer();
    }
}

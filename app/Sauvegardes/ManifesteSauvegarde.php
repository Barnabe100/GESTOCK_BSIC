<?php

namespace App\Sauvegardes;

/**
 * Manifeste d'une sauvegarde (JSON, à côté de l'archive) : identification,
 * provenance, empreinte, inventaire des objets. Il fait foi pour
 * reconstruire le catalogue. Il est AUTHENTIFIÉ (HMAC-SHA256, sous-clé
 * dérivée de la clé de sauvegarde) : toute modification est détectée.
 * Il ne contient aucun secret.
 */
final class ManifesteSauvegarde
{
    public const FORMAT = 1;

    /** Ajoute l'authentification au contenu. */
    public static function signer(array $contenu, CleSauvegarde $cle): array
    {
        unset($contenu['authentification']);
        $contenu['format'] = self::FORMAT;
        $contenu['cle_id'] = $cle->identifiant;
        $contenu['authentification'] = hash_hmac('sha256', self::canonique($contenu), $cle->authentification());

        return $contenu;
    }

    /** Vrai si le manifeste n'a pas été modifié (clé retrouvée par son identifiant). */
    public static function authentique(array $manifeste): bool
    {
        $attendu = (string) ($manifeste['authentification'] ?? '');
        $cleId = (string) ($manifeste['cle_id'] ?? '');
        if ($attendu === '' || $cleId === '') {
            return false;
        }
        $cle = CleSauvegarde::pourIdentifiant($cleId);
        $contenu = $manifeste;
        unset($contenu['authentification']);

        return hash_equals(hash_hmac('sha256', self::canonique($contenu), $cle->authentification()), $attendu);
    }

    public static function ecrire(string $chemin, array $manifeste): void
    {
        $temporaire = $chemin.'.'.bin2hex(random_bytes(4)).'.tmp';
        $ancien = umask(0077);
        try {
            if (@file_put_contents($temporaire, json_encode($manifeste, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)."\n", LOCK_EX) === false) {
                throw new SauvegardeException('Écriture du manifeste impossible (espace disque ou droits).');
            }
            chmod($temporaire, 0600);
            if (! @rename($temporaire, $chemin)) {
                throw new SauvegardeException('Finalisation du manifeste impossible.');
            }
        } finally {
            umask($ancien);
            if (is_file($temporaire)) {
                @unlink($temporaire);
            }
        }
    }

    public static function lire(string $chemin): array
    {
        $texte = @file_get_contents($chemin);
        if ($texte === false) {
            throw new IntegriteException('Manifeste absent ou illisible : '.basename($chemin));
        }
        $donnees = json_decode($texte, true);
        if (! is_array($donnees)) {
            throw new IntegriteException('Manifeste altéré (JSON invalide) : '.basename($chemin));
        }

        return $donnees;
    }

    /** Sérialisation stable (clés triées récursivement). */
    public static function canonique(array $donnees): string
    {
        $trier = function (array $t) use (&$trier): array {
            if (! array_is_list($t)) {
                ksort($t);
            }
            foreach ($t as $k => $v) {
                if (is_array($v)) {
                    $t[$k] = $trier($v);
                }
            }

            return $t;
        };

        return json_encode($trier($donnees), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION);
    }
}

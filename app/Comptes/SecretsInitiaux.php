<?php

namespace App\Comptes;

/**
 * Décision C (01/12/2026) : deux secrets distincts pour deux fonctions.
 *
 * - GESTOK_MOT_DE_PASSE_INITIAL (gestok.mot_de_passe_initial) : mot de passe
 *   provisoire des comptes IMPORTÉS et de la rotation des mots de passe
 *   exposés (gestok:mots-de-passe-exposes --appliquer).
 * - GESTOK_SEED_MOT_DE_PASSE (gestok.seed_mot_de_passe) : mot de passe des
 *   comptes privilégiés d'INSTALLATION (UserSeeder).
 *
 * Le contrôle a lieu au moment où la fonctionnalité s'exécute, jamais au
 * démarrage de l'application. Aucune valeur de secours : une variable n'est
 * jamais remplacée par l'autre ni par une valeur par défaut. Les messages
 * d'erreur ne contiennent jamais la valeur du secret.
 */
final class SecretsInitiaux
{
    public const INITIAL = 'GESTOK_MOT_DE_PASSE_INITIAL';

    public const SEED = 'GESTOK_SEED_MOT_DE_PASSE';

    private const CLES = [
        self::INITIAL => 'gestok.mot_de_passe_initial',
        self::SEED => 'gestok.seed_mot_de_passe',
    ];

    public const LONGUEUR_MINIMALE = 12;

    /** Fragments qui rendent un secret prévisible (comparaison sans casse). */
    private const PREVISIBLES = ['password', 'motdepasse', 'gestok', 'bsic', 'azerty', 'qwerty', 'admin', '123456', 'changeme'];

    /** Mot de passe provisoire des comptes importés et de la rotation. */
    public static function motDePasseInitial(): string
    {
        return self::verifier(self::INITIAL);
    }

    /** Mot de passe des comptes privilégiés d'installation. */
    public static function motDePasseSeed(): string
    {
        return self::verifier(self::SEED);
    }

    /**
     * Contrôle d'un secret au moment de son usage.
     *
     * @throws SecretInvalide message explicite, sans la valeur
     */
    public static function verifier(string $variable): string
    {
        $valeur = config(self::CLES[$variable]);

        if (! is_string($valeur) || trim($valeur) === '') {
            throw new SecretInvalide("{$variable} n'est pas configuré dans le fichier .env du serveur.");
        }

        if ($erreur = self::faiblesse($valeur)) {
            throw new SecretInvalide("{$variable} est trop faible : {$erreur}");
        }

        $autre = $variable === self::INITIAL ? self::SEED : self::INITIAL;
        $valeurAutre = config(self::CLES[$autre]);

        if (is_string($valeurAutre) && $valeurAutre !== '' && hash_equals($valeurAutre, $valeur)) {
            throw new SecretInvalide(self::INITIAL.' et '.self::SEED.' doivent être deux secrets distincts.');
        }

        return $valeur;
    }

    /** Motif de faiblesse (sans la valeur), ou null si le secret est robuste. */
    public static function faiblesse(string $valeur): ?string
    {
        if (mb_strlen($valeur) < self::LONGUEUR_MINIMALE) {
            return 'au moins '.self::LONGUEUR_MINIMALE.' caractères sont exigés.';
        }

        if (! preg_match('/[A-Z]/', $valeur) || ! preg_match('/[a-z]/', $valeur) || ! preg_match('/[0-9]/', $valeur) || ! preg_match('/[^A-Za-z0-9]/', $valeur)) {
            return 'il doit contenir une majuscule, une minuscule, un chiffre et un caractère spécial.';
        }

        $normalise = mb_strtolower($valeur);
        foreach (self::PREVISIBLES as $fragment) {
            if (str_contains($normalise, $fragment)) {
                return 'il contient un mot ou une suite trop prévisible.';
            }
        }

        return null;
    }
}

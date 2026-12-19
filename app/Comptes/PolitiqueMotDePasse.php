<?php

namespace App\Comptes;

/**
 * Lot U (C7, décision U-2) : politique UNIQUE des mots de passe saisis dans
 * GESTOK, quel que soit le point d'entrée :
 * - création et modification d'un compte par un administrateur ;
 * - modification de son propre mot de passe (fiche, profil, changement imposé) ;
 * - réinitialisation par e-mail.
 *
 * Règle reprise à l'identique de celle déjà appliquée au changement imposé et
 * au profil : au moins 12 caractères, une majuscule, une minuscule, un chiffre
 * et un caractère spécial parmi @ $ ! % * # ? &.
 *
 * Les secrets d'installation (GESTOK_MOT_DE_PASSE_INITIAL, seed) gardent leur
 * propre contrôle (SecretsInitiaux) : ce ne sont pas des saisies d'utilisateur.
 */
final class PolitiqueMotDePasse
{
    public const LONGUEUR_MINIMALE = 12;

    /** Règles de validation Laravel du champ « password » (confirmation exigée). */
    public static function regles(): array
    {
        return [
            'required',
            'string',
            'confirmed',
            'min:'.self::LONGUEUR_MINIMALE,
            'regex:/[A-Z]/',
            'regex:/[a-z]/',
            'regex:/[0-9]/',
            'regex:/[@$!%*#?&]/',
        ];
    }

    /** Messages en français, identiques sur tous les points d'entrée. */
    public static function messages(string $champ = 'password'): array
    {
        return [
            "{$champ}.required" => 'Le mot de passe est obligatoire.',
            "{$champ}.confirmed" => 'Les mots de passe ne correspondent pas.',
            "{$champ}.min" => 'Le mot de passe doit contenir au moins '.self::LONGUEUR_MINIMALE.' caractères.',
            // Messages existants (changement imposé, profil), repris à l'identique.
            "{$champ}.regex" => 'Le mot de passe doit contenir une majuscule, une minuscule, un chiffre et un caractère spécial.',
        ];
    }

    /** Texte d'aide affiché dans les formulaires. */
    public static function description(): string
    {
        return 'Au moins '.self::LONGUEUR_MINIMALE.' caractères, avec une majuscule, une minuscule, un chiffre et un caractère spécial (@ $ ! % * # ? &).';
    }
}

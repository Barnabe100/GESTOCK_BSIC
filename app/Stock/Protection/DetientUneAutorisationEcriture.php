<?php

namespace App\Stock\Protection;

use Closure;

/**
 * H2d : autorisation d'écriture détenue par le propriétaire d'une donnée de
 * stock (RegistreStock, CoutStockInitial).
 *
 * - Chaque classe qui utilise ce trait possède SA propre autorisation
 *   (propriété statique privée) : seule cette classe peut l'ouvrir
 *   (méthode privée `sousAutorisation`) ; les gardes ne peuvent que la
 *   consulter ou la consommer.
 * - Les gardes n'interrogent que RegistreStock et CoutStockInitial : une
 *   autre classe qui utiliserait ce trait n'obtiendrait aucun droit.
 * - L'autorisation ne vit que le temps de l'écriture qu'elle couvre ; ce
 *   n'est pas un indicateur permanent : elle est refermée par `finally`,
 *   même en cas d'erreur, et une seule peut être ouverte à la fois.
 */
trait DetientUneAutorisationEcriture
{
    private static ?AutorisationEcriture $autorisationEcriture = null;

    /** Exécute l'écriture sous l'autorisation donnée, puis la referme. */
    private static function sousAutorisation(AutorisationEcriture $autorisation, Closure $ecriture): mixed
    {
        if (self::$autorisationEcriture !== null) {
            throw new EcritureStockInterdite('Une autorisation d’écriture de stock est déjà ouverte : une seule écriture autorisée à la fois.');
        }

        self::$autorisationEcriture = $autorisation;
        try {
            return $ecriture();
        } finally {
            self::$autorisationEcriture = null;
        }
    }

    /**
     * Consultation sans consommation (garde d'un événement de modèle, avant
     * l'écriture elle-même).
     *
     * @param  list<string>  $colonnes
     */
    public static function autorisationOuverte(string $connexion, string $table, string $operation, ?int $articleId, array $colonnes = [], ?string $nature = null): bool
    {
        return self::$autorisationEcriture?->permet($connexion, $table, $operation, $articleId, $colonnes, $nature) ?? false;
    }

    /**
     * Consommation par la garde du constructeur de requêtes, au moment de
     * l'écriture : vrai une seule fois, pour l'écriture exactement autorisée.
     *
     * @param  list<string>  $colonnes
     */
    public static function consommerAutorisation(string $connexion, string $table, string $operation, ?int $articleId, array $colonnes = []): bool
    {
        if (! self::autorisationOuverte($connexion, $table, $operation, $articleId, $colonnes)) {
            return false;
        }
        self::$autorisationEcriture->consommer();

        return true;
    }
}

<?php

namespace App\Stock;

use App\Models\Commande;
use App\Models\Demande;
use App\Models\Inventaire;

/**
 * Correctif final D2 : origine générique des mouvements de stock.
 *
 * Un mouvement porte :
 * - source_type : type d'opération à l'origine du mouvement ;
 * - source_id : identifiant INTERNE de l'opération source (relation
 *   polymorphique applicative, sans clé étrangère SQL) ;
 * - reference_source : référence métier lisible, recopiée et conservée même
 *   si la source n'est plus accessible ;
 * - motif : description lisible.
 *
 * Les types sans entité source (mise au rebut, futurs ajustements ou
 * inventaires) n'ont pas de source_id. Les types prévus pour la suite sont
 * déclarés ici pour que l'architecture puisse les accueillir sans migration.
 */
final class OrigineMouvement
{
    public const DEMANDE = 'DEMANDE';
    public const COMMANDE = 'COMMANDE';
    public const MISE_AU_REBUT = 'MISE_AU_REBUT';

    // Module Inventaire : ajustement d'inventaire validé (source = inventaire).
    public const INVENTAIRE = 'INVENTAIRE';

    // Origines prévues, pas encore produites par l'application.
    public const AJUSTEMENT = 'AJUSTEMENT';
    public const APPROVISIONNEMENT = 'APPROVISIONNEMENT';
    public const TRANSFERT = 'TRANSFERT';

    /** Type => classe du modèle source (null : pas d'entité source). */
    public const SOURCES = [
        self::DEMANDE => Demande::class,
        self::COMMANDE => Commande::class,
        self::MISE_AU_REBUT => null,
        self::INVENTAIRE => Inventaire::class,
        self::AJUSTEMENT => null,
        self::APPROVISIONNEMENT => null,
        self::TRANSFERT => null,
    ];

    public static function estConnu(?string $type): bool
    {
        return $type !== null && array_key_exists($type, self::SOURCES);
    }

    /** Le type désigne-t-il une entité source (source_id et référence obligatoires) ? */
    public static function aUneEntiteSource(string $type): bool
    {
        return (self::SOURCES[$type] ?? null) !== null;
    }

    /** Motif lisible d'une livraison de demande (référence métier, jamais l'identifiant interne). */
    public static function motifLivraisonDemande(Demande $demande): string
    {
        return 'Livraison demande '.$demande->numero;
    }

    /** Ancien motif des livraisons (avant le numéro métier) : reconnu par l'anti-rejeu. */
    public static function ancienMotifLivraisonDemande(Demande $demande): string
    {
        return 'Livraison demande N° '.$demande->id;
    }
}

<?php

namespace App\Stock\Registre;

use App\Support\FormatDate;

/**
 * H3 (D-02) : refus métier d'une date de mouvement hors chronologie, levé par
 * RegistreStock sous le verrou de l'article. Le message est destiné à
 * l'utilisateur ; l'appelant l'affiche tel quel.
 *
 * Raisons, dans l'ordre où elles sont contrôlées :
 * - FUTURE : date postérieure à aujourd'hui ;
 * - AVANT_COMMANDE : réception antérieure à la date de la commande ;
 * - AVANT_COMPTAGE : date antérieure au dernier comptage d'inventaire ;
 * - AVANT_MOUVEMENT : date antérieure au dernier mouvement de l'article ;
 * - AVANT_CREATION : sans mouvement, date antérieure à la création de l'article.
 */
final class DateHorsChronologie extends ErreurRegistreStock
{
    public const FUTURE = 'FUTURE';

    public const AVANT_COMMANDE = 'AVANT_COMMANDE';

    public const AVANT_COMPTAGE = 'AVANT_COMPTAGE';

    public const AVANT_MOUVEMENT = 'AVANT_MOUVEMENT';

    public const AVANT_CREATION = 'AVANT_CREATION';

    /**
     * @param  string  $date  date demandée (AAAA-MM-JJ)
     * @param  string  $reference  date de référence dépassée (AAAA-MM-JJ)
     */
    public function __construct(
        public readonly string $raison,
        public readonly int $articleId,
        public readonly string $libelle,
        public readonly string $date,
        public readonly string $reference,
    ) {
        parent::__construct(self::message($raison, $libelle, $date, $reference));
    }

    private static function message(string $raison, string $libelle, string $date, string $reference): string
    {
        $d = FormatDate::jour($date);
        $r = FormatDate::jour($reference);
        $article = $libelle !== '' ? ' de l’article « '.$libelle.' »' : '';

        return match ($raison) {
            self::FUTURE => "La date {$d} est postérieure à aujourd’hui ({$r}) : aucun mouvement de stock ne peut être daté dans le futur.",
            self::AVANT_COMMANDE => "La date de réception {$d} est antérieure à la date de la commande ({$r}).",
            // Message d'origine du module Inventaire (plancher du comptage), conservé à l'identique.
            self::AVANT_COMPTAGE => "La date {$d} est antérieure au comptage d’inventaire du {$r}{$article} : aucun mouvement ne peut être daté avant ce comptage.",
            self::AVANT_MOUVEMENT => "La date {$d} est antérieure au dernier mouvement de stock du {$r}{$article} : aucun mouvement ne peut être antidaté.",
            self::AVANT_CREATION => "La date {$d} est antérieure à la création{$article}, le {$r} : aucun mouvement ne peut la précéder.",
            default => "La date {$d} est hors chronologie{$article}.",
        };
    }
}

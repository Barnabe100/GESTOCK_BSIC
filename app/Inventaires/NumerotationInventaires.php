<?php

namespace App\Inventaires;

use Illuminate\Support\Facades\DB;

/**
 * Référence d'inventaire INV-AAAA-NNNN, générée atomiquement avec le même
 * compteur que les demandes (table compteurs_numeros, préfixe distinct) :
 * deux créations simultanées obtiennent deux références différentes ; une
 * référence consommée par une création annulée n'est pas réutilisée.
 */
class NumerotationInventaires
{
    public const PREFIXE = 'INV';

    public function prochaineReference(?int $annee = null): string
    {
        $annee ??= (int) now()->format('Y');
        $maintenant = now();

        DB::statement(
            'INSERT INTO compteurs_numeros (prefixe, annee, dernier, created_at, updated_at) VALUES (?, ?, LAST_INSERT_ID(1), ?, ?) '
            .'ON DUPLICATE KEY UPDATE dernier = LAST_INSERT_ID(dernier + 1), updated_at = VALUES(updated_at)',
            [self::PREFIXE, $annee, $maintenant, $maintenant]
        );

        $rang = (int) DB::selectOne('SELECT LAST_INSERT_ID() AS rang')->rang;

        return sprintf('%s-%04d-%04d', self::PREFIXE, $annee, $rang);
    }
}

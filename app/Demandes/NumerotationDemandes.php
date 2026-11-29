<?php

namespace App\Demandes;

use Illuminate\Support\Facades\DB;

/**
 * Évolution du module Demandes, lot 3 (D12) : numéro métier DEM-AAAA-NNNNNN.
 *
 * - Centralisé : seul point de génération (appelé à la création du modèle).
 * - Atomique et sûr en concurrence : une seule instruction
 *   INSERT … ON DUPLICATE KEY UPDATE dernier = LAST_INSERT_ID(dernier + 1)
 *   incrémente le compteur de l'année sous verrou de ligne ; LAST_INSERT_ID()
 *   est propre à la connexion. Deux créations simultanées obtiennent donc deux
 *   numéros différents, sans interblocage.
 * - Protégé contre les doublons : contrainte d'unicité sur demandes.numero.
 * - Un numéro consommé par une création annulée n'est pas réutilisé (une
 *   séquence peut présenter des trous ; jamais de doublon).
 * - Le numéro ne remplace ni la clé primaire ni l'ULID public.
 */
class NumerotationDemandes
{
    public const PREFIXE = 'DEM';

    public function prochainNumero(int $annee): string
    {
        $maintenant = now();

        DB::statement(
            'INSERT INTO compteurs_numeros (prefixe, annee, dernier, created_at, updated_at) VALUES (?, ?, LAST_INSERT_ID(1), ?, ?) '
            .'ON DUPLICATE KEY UPDATE dernier = LAST_INSERT_ID(dernier + 1), updated_at = VALUES(updated_at)',
            [self::PREFIXE, $annee, $maintenant, $maintenant]
        );

        $rang = (int) DB::selectOne('SELECT LAST_INSERT_ID() AS rang')->rang;

        return self::formater($annee, $rang);
    }

    public static function formater(int $annee, int $rang): string
    {
        return sprintf('%s-%04d-%06d', self::PREFIXE, $annee, $rang);
    }

    public static function estValide(?string $numero): bool
    {
        return is_string($numero) && preg_match('/^DEM-\d{4}-\d{6}$/', $numero) === 1;
    }
}

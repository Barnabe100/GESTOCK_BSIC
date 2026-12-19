<?php

namespace App\Support;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;

/**
 * Lot J (E-03, A-22) : passage contrôlé de clés étrangères en RESTRICT, sur
 * le modèle de H2e (ProtectionsBase) :
 * - les clés sont identifiées par leurs colonnes (jamais par leur nom) ;
 * - les types des colonnes liées et les références orphelines sont contrôlés
 *   pour TOUTES les clés AVANT la moindre instruction DDL : en cas d'écart,
 *   exception explicite et aucune structure modifiée ;
 * - idempotent : une clé déjà en RESTRICT (ou NO ACTION) n'est pas touchée ;
 *   une clé absente est créée ; une clé en CASCADE est remplacée.
 */
final class ClesEtrangeresProtegees
{
    /** @param array<string, array{0: string, 1: string, 2: string}> $cles nom standard => [table, colonne, table référencée] */
    public static function exigerPreconditions(array $cles, string $contexte): void
    {
        $ecarts = [];
        foreach ($cles as [$table, $colonne, $reference]) {
            if (! Schema::hasTable($table) || ! Schema::hasTable($reference)) {
                $ecarts[] = "table {$table} ou {$reference} absente";

                continue;
            }
            if (($incompatibilite = ProtectionsBase::incompatibiliteDeType($table, $colonne, $reference)) !== null) {
                $ecarts[] = $incompatibilite;
            }
            $orphelines = DB::table("{$table} as x")->leftJoin("{$reference} as p", 'p.id', '=', "x.{$colonne}")
                ->whereNotNull("x.{$colonne}")->whereNull('p.id')->orderBy('x.id')->limit(20)->pluck('x.id')->all();
            if ($orphelines !== []) {
                $ecarts[] = "{$table}.{$colonne} : références orphelines (identifiants : ".implode(', ', $orphelines).')';
            }
        }

        if ($ecarts !== []) {
            throw new RuntimeException("GESTOK {$contexte} : préconditions non remplies, aucune contrainte modifiée : "
                .implode(' | ', $ecarts).'. Les données ne sont jamais corrigées automatiquement : analyser avant de relancer. Voir docs/PROCEDURE_MISE_A_JOUR_GESTOK.md.');
        }
    }

    /** @param array<string, array{0: string, 1: string, 2: string}> $cles */
    public static function appliquer(array $cles, string $regle, string $contexte): void
    {
        self::exigerPreconditions($cles, $contexte);

        foreach ($cles as $nom => [$table, $colonne, $reference]) {
            $actuelle = self::lireCle($table, $colonne, $reference);
            $dejaFaite = $actuelle !== null && ($regle === 'restrict'
                ? in_array($actuelle->DELETE_RULE, ProtectionsBase::REGLES_RESTRICT, true)
                : $actuelle->DELETE_RULE === 'CASCADE');
            if ($dejaFaite) {
                continue;
            }
            Schema::table($table, function (Blueprint $t) use ($actuelle, $nom, $colonne, $reference, $regle) {
                if ($actuelle !== null) {
                    $t->dropForeign($actuelle->CONSTRAINT_NAME);
                }
                $cle = $t->foreign($colonne, $nom)->references('id')->on($reference);
                $regle === 'restrict' ? $cle->restrictOnDelete() : $cle->cascadeOnDelete();
            });
        }
    }

    /** Règle ON DELETE actuelle de chaque clé (null si absente). @return array<string, ?string> */
    public static function regles(array $cles): array
    {
        $regles = [];
        foreach ($cles as [$table, $colonne, $reference]) {
            $regles["{$table}.{$colonne}"] = self::lireCle($table, $colonne, $reference)?->DELETE_RULE;
        }

        return $regles;
    }

    private static function lireCle(string $table, string $colonne, string $reference): ?object
    {
        return DB::table('information_schema.KEY_COLUMN_USAGE as k')
            ->join('information_schema.REFERENTIAL_CONSTRAINTS as r', function ($j) {
                $j->on('r.CONSTRAINT_SCHEMA', '=', 'k.CONSTRAINT_SCHEMA')->on('r.CONSTRAINT_NAME', '=', 'k.CONSTRAINT_NAME');
            })
            ->where('k.TABLE_SCHEMA', DB::connection()->getDatabaseName())->where('k.TABLE_NAME', $table)
            ->where('k.COLUMN_NAME', $colonne)->where('k.REFERENCED_TABLE_NAME', $reference)
            ->select('k.CONSTRAINT_NAME', 'r.DELETE_RULE')
            ->first();
    }
}

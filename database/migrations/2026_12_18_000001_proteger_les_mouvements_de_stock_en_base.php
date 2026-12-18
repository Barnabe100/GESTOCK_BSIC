<?php

use App\Support\ProtectionsBase;
use Illuminate\Database\Migrations\Migration;

/**
 * H2e : protections en base OBLIGATOIRES de l'intégrité du stock.
 *
 * - M-2 : `mouvement_stocks.article_id`, `articles.categorie_id` et
 *   `articles.type_article_id` passent de CASCADE à RESTRICT, après contrôle
 *   des références orphelines (jamais corrigées automatiquement) ;
 * - M-1 : déclencheurs `mouvements_modification_interdite` (BEFORE UPDATE)
 *   et `mouvements_suppression_interdite` (BEFORE DELETE) sur
 *   `mouvement_stocks` : un mouvement n'est jamais modifié ni supprimé.
 *
 * Exécutée après 2026_12_17_000002 (colonnes `sens` et `inventaire_ligne_id`) :
 * sur une base neuve, toutes les colonnes existent avant la création des
 * déclencheurs. Le groupe historique (« anomalie_d », 2026_11_30_000002) est
 * recréé s'il est absent ou non conforme.
 *
 * À la différence de la migration historique, AUCUN échec n'est toléré :
 * moteur trop ancien, références orphelines, privilège manquant ou
 * protection non conforme après installation lèvent une exception explicite,
 * et la migration n'est pas enregistrée comme exécutée. Elle est rejouable
 * (déclencheurs recréés, clé déjà en RESTRICT laissée telle quelle).
 *
 * Retour arrière : suppression des SEULS déclencheurs H2e et retour des trois
 * clés à CASCADE ; les déclencheurs historiques sont conservés.
 */
return new class extends Migration
{
    public function up(): void
    {
        ProtectionsBase::exigerMoteurCompatible();
        ProtectionsBase::exigerAucuneReferenceOrpheline();
        ProtectionsBase::appliquerRestrict();
        ProtectionsBase::installerDeclencheursObligatoires();
        ProtectionsBase::exigerProtectionsConformes();
    }

    public function down(): void
    {
        ProtectionsBase::exigerMoteurCompatible();
        ProtectionsBase::supprimer(ProtectionsBase::GROUPE_H2E);
        ProtectionsBase::retablirCascade();
    }
};

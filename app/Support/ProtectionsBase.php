<?php

namespace App\Support;

use Illuminate\Support\Facades\DB;

/**
 * Anomalie D : protections complémentaires EN BASE (MySQL et MariaDB).
 *
 * - `demandes_interdire_suppression_si_mouvements` : refuse la suppression
 *   physique (DELETE) d'une demande à l'origine d'un mouvement de stock
 *   (origine DEMANDE, ou ancien motif exact « Livraison demande N° {id} ») ;
 * - `mouvements_origine_immuable` : refuse toute modification d'une origine
 *   déjà enregistrée (source_type, source_id, reference_source).
 *
 * Limites (documentées) :
 * - la création d'un déclencheur exige le privilège TRIGGER ; lorsque la
 *   journalisation binaire est active, elle exige aussi SUPER ou
 *   `log_bin_trust_function_creators = 1` ;
 * - MySQL et MariaDB n'exécutent PAS les déclencheurs lors des suppressions en
 *   cascade (clé étrangère `demandes.user_id … ON DELETE CASCADE`) : ce chemin
 *   reste couvert par la règle applicative existante (un compte porteur de
 *   demandes ou de mouvements n'est jamais supprimé, Q9).
 */
class ProtectionsBase
{
    public const DECLENCHEURS = [
        'demandes_interdire_suppression_si_mouvements' => 'demandes',
        'mouvements_origine_immuable' => 'mouvement_stocks',
    ];

    public static function creer(): void
    {
        self::supprimer();

        DB::unprepared(<<<'SQL'
CREATE TRIGGER demandes_interdire_suppression_si_mouvements BEFORE DELETE ON demandes
FOR EACH ROW
BEGIN
    IF EXISTS (
        SELECT 1 FROM mouvement_stocks m
        WHERE (m.source_type = 'DEMANDE' AND m.source_id = OLD.id)
           OR (m.source_type IS NULL AND m.type = 'SORTIE' AND m.motif = CONCAT('Livraison demande N° ', OLD.id))
    ) THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'GESTOK : demande a l''origine de mouvements de stock, suppression interdite.';
    END IF;
END
SQL);

        DB::unprepared(<<<'SQL'
CREATE TRIGGER mouvements_origine_immuable BEFORE UPDATE ON mouvement_stocks
FOR EACH ROW
BEGIN
    IF (OLD.source_type IS NOT NULL AND NOT (NEW.source_type <=> OLD.source_type))
       OR (OLD.source_id IS NOT NULL AND NOT (NEW.source_id <=> OLD.source_id))
       OR (OLD.reference_source IS NOT NULL AND NOT (NEW.reference_source <=> OLD.reference_source)) THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'GESTOK : l''origine d''un mouvement de stock est immuable.';
    END IF;
END
SQL);
    }

    public static function supprimer(): void
    {
        foreach (array_keys(self::DECLENCHEURS) as $nom) {
            DB::unprepared("DROP TRIGGER IF EXISTS {$nom}");
        }
    }

    /** @return array<string, bool> déclencheur => présent dans la base courante */
    public static function etat(): array
    {
        $presents = DB::table('information_schema.TRIGGERS')
            ->where('TRIGGER_SCHEMA', DB::connection()->getDatabaseName())
            ->whereIn('TRIGGER_NAME', array_keys(self::DECLENCHEURS))
            ->pluck('TRIGGER_NAME')->all();

        $etat = [];
        foreach (array_keys(self::DECLENCHEURS) as $nom) {
            $etat[$nom] = in_array($nom, $presents, true);
        }

        return $etat;
    }
}

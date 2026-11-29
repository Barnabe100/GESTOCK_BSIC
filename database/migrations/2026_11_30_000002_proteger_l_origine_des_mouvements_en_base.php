<?php

use App\Support\ProtectionsBase;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Anomalie D : protections complémentaires en base (déclencheurs), en plus des
 * gardes applicatives existantes (modèles Demande et MouvementStock).
 *
 * Si le serveur refuse la création (privilège TRIGGER absent, journalisation
 * binaire sans SUPER), la migration ne bloque pas le déploiement : elle
 * l'écrit dans le journal, et la commande `php artisan
 * gestok:verifier-protections-base` indique l'état RÉEL. Les gardes
 * applicatives restent actives dans tous les cas.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! in_array(DB::getDriverName(), ['mysql', 'mariadb'], true)) {
            return;
        }

        try {
            ProtectionsBase::creer();
        } catch (QueryException $e) {
            Log::warning('GESTOK : protections en base non créées (privilèges insuffisants ?) : '.$e->getMessage());
            fwrite(STDERR, "ATTENTION : protections en base non créées ; vérifier avec php artisan gestok:verifier-protections-base\n");
        }
    }

    public function down(): void
    {
        if (in_array(DB::getDriverName(), ['mysql', 'mariadb'], true)) {
            ProtectionsBase::supprimer();
        }
    }
};

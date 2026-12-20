<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Réglages globaux du module (une seule ligne). */
class SauvegardeParametres extends Model
{
    protected $table = 'sauvegarde_parametres';

    protected $guarded = ['id'];

    protected $casts = [
        'minimum_verifiees' => 'integer',
        'conservation_manuelles_jours' => 'integer',
        'seuil_alerte_pourcent' => 'integer',
        'seuil_alerte_mo' => 'integer',
        'dernier_passage_planificateur_le' => 'datetime',
    ];

    /** La ligne de réglages (créée par la migration ; recréée si absente). */
    public static function courants(): self
    {
        return self::query()->orderBy('id')->first() ?? self::query()->create([]);
    }
}

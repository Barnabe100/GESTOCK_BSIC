<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Lot JF (JF-4) : indicateur « année complète » d'un calendrier des jours
 * fériés. Signification inchangée : true seulement quand TOUTES les dates de
 * l'année sont connues (fêtes mobiles comprises) ; sinon la lacune est
 * signalée dans le journal de l'application et seules les dates présentes
 * sont exclues des délais.
 */
class CalendrierJoursFeries extends Model
{
    protected $table = 'calendriers_jours_feries';

    protected $fillable = ['annee', 'complet'];

    protected $casts = [
        'annee' => 'integer',
        'complet' => 'boolean',
    ];
}

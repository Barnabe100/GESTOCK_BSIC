<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Politique de sauvegarde automatique (fréquence, horaire, rétention). */
class SauvegardePolitique extends Model
{
    public const QUOTIDIENNE = 'quotidienne';
    public const HEBDOMADAIRE = 'hebdomadaire';
    public const MENSUELLE = 'mensuelle';

    public const FREQUENCES = [
        self::QUOTIDIENNE => 'Quotidienne',
        self::HEBDOMADAIRE => 'Hebdomadaire',
        self::MENSUELLE => 'Mensuelle',
    ];

    public const JOURS = [1 => 'Lundi', 2 => 'Mardi', 3 => 'Mercredi', 4 => 'Jeudi', 5 => 'Vendredi', 6 => 'Samedi', 7 => 'Dimanche'];

    protected $table = 'sauvegarde_politiques';

    protected $guarded = ['id'];

    protected $casts = [
        'active' => 'boolean',
        'jours' => 'array',
        'jour_du_mois' => 'integer',
        'derniere_execution_le' => 'datetime',
        'prochaine_execution_le' => 'datetime',
    ];

    public function sauvegardes()
    {
        return $this->hasMany(Sauvegarde::class, 'politique_id');
    }

    public function resumeFrequence(): string
    {
        return match ($this->frequence) {
            self::HEBDOMADAIRE => 'Chaque '.implode(', ', array_map(fn ($j) => mb_strtolower(self::JOURS[(int) $j] ?? '?'), $this->jours ?? [])).' à '.$this->heure,
            self::MENSUELLE => 'Le '.$this->jour_du_mois.' de chaque mois à '.$this->heure,
            default => 'Chaque jour à '.$this->heure,
        };
    }
}

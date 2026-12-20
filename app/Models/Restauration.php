<?php

namespace App\Models;

use App\Models\Concerns\AIdentifiantPublic;
use Illuminate\Database\Eloquent\Model;

/** Exécution d'une restauration (demande approuvée ou essai) vers une base neuve. */
class Restauration extends Model
{
    use AIdentifiantPublic;

    public const DEMANDE = 'demande';
    public const ESSAI = 'essai';

    public const EN_COURS = 'en_cours';
    public const REUSSIE = 'reussie';
    public const REUSSIE_AVEC_ANOMALIES = 'reussie_avec_anomalies';
    public const ECHEC = 'echec';

    public const LIBELLES = [
        self::EN_COURS => 'En cours',
        self::REUSSIE => 'Réussie, contrôles conformes',
        self::REUSSIE_AVEC_ANOMALIES => 'Importée, contrôles en anomalie',
        self::ECHEC => 'Échec',
    ];

    protected $guarded = ['id'];

    protected $casts = [
        'base_creee' => 'boolean',
        'conservee' => 'boolean',
        'reconstitution_declencheurs' => 'boolean',
        'rapport' => 'array',
        'base_supprimee_le' => 'datetime',
        'demarree_le' => 'datetime',
        'terminee_le' => 'datetime',
    ];

    public function sauvegarde()
    {
        return $this->belongsTo(Sauvegarde::class);
    }

    public function demande()
    {
        return $this->belongsTo(RestaurationDemande::class, 'restauration_demande_id');
    }

    public function libelleStatut(): string
    {
        return self::LIBELLES[$this->statut] ?? $this->statut;
    }
}

<?php

namespace App\Models;

use App\Models\Concerns\AIdentifiantPublic;
use Illuminate\Database\Eloquent\Model;

/** Demande de restauration vers une base neuve (approbation par un tiers). */
class RestaurationDemande extends Model
{
    use AIdentifiantPublic;

    public const EN_ATTENTE = 'en_attente';
    public const APPROUVEE = 'approuvee';
    public const REFUSEE = 'refusee';
    public const ANNULEE = 'annulee';
    public const EN_COURS = 'en_cours';
    public const TERMINEE = 'terminee';
    public const ECHEC = 'echec';

    public const LIBELLES = [
        self::EN_ATTENTE => 'En attente d’approbation',
        self::APPROUVEE => 'Approuvée, en attente d’exécution',
        self::REFUSEE => 'Refusée',
        self::ANNULEE => 'Annulée',
        self::EN_COURS => 'En cours d’exécution',
        self::TERMINEE => 'Terminée',
        self::ECHEC => 'Échec',
    ];

    protected $table = 'restauration_demandes';

    protected $guarded = ['id'];

    protected $casts = [
        'reconstituer_declencheurs' => 'boolean',
        'decision_le' => 'datetime',
    ];

    public function sauvegarde()
    {
        return $this->belongsTo(Sauvegarde::class);
    }

    public function demandeur()
    {
        return $this->belongsTo(User::class, 'demandeur_id');
    }

    public function approbateur()
    {
        return $this->belongsTo(User::class, 'approbateur_id');
    }

    public function restaurations()
    {
        return $this->hasMany(Restauration::class)->orderByDesc('id');
    }

    public function libelleStatut(): string
    {
        return self::LIBELLES[$this->statut] ?? $this->statut;
    }
}

<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use LogicException;

/**
 * Événement du journal des décisions d'une demande (D6). Ajout seul : une
 * tentative de modification ou de suppression par l'application est refusée.
 * Écriture uniquement par App\Demandes\JournalDemandes.
 */
class HistoriqueDemande extends Model
{
    public const UPDATED_AT = null;

    protected $table = 'historique_demandes';

    protected $fillable = [
        'demande_id', 'action', 'etape', 'statut_avant', 'statut_apres',
        'motif', 'donnees', 'effectue_par', 'auteur', 'created_at',
    ];

    protected $casts = [
        'donnees' => 'array',
        'created_at' => 'datetime',
    ];

    protected static function booted(): void
    {
        static::updating(function () {
            throw new LogicException('Un événement du journal des demandes ne peut pas être modifié.');
        });

        static::deleting(function () {
            throw new LogicException('Un événement du journal des demandes ne peut pas être supprimé.');
        });
    }

    public function demande()
    {
        return $this->belongsTo(Demande::class);
    }

    public function auteurCompte()
    {
        return $this->belongsTo(User::class, 'effectue_par');
    }

    public function estUnRejet(): bool
    {
        return in_array($this->action, \App\Demandes\JournalDemandes::REJETS, true);
    }

    public function libelleAction(): string
    {
        return \App\Demandes\JournalDemandes::LIBELLES_ACTIONS[$this->action] ?? $this->action;
    }

    public function libelleEtape(): string
    {
        return \App\Demandes\JournalDemandes::LIBELLES_ETAPES[$this->etape] ?? $this->etape;
    }
}

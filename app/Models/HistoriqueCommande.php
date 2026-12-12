<?php

namespace App\Models;

use App\Commandes\JournalCommandes;
use Illuminate\Database\Eloquent\Model;
use LogicException;

/**
 * Événement du journal des décisions d'une commande (lot C). Ajout seul :
 * modification et suppression refusées. Écriture uniquement par
 * App\Commandes\JournalCommandes.
 */
class HistoriqueCommande extends Model
{
    public const UPDATED_AT = null;

    protected $table = 'historique_commandes';

    protected $fillable = [
        'commande_id', 'action', 'statut_avant', 'statut_apres',
        'motif', 'donnees', 'effectue_par', 'auteur', 'created_at',
    ];

    protected $casts = [
        'donnees' => 'array',
        'created_at' => 'datetime',
    ];

    protected static function booted(): void
    {
        static::updating(function () {
            throw new LogicException('Un événement du journal des commandes ne peut pas être modifié.');
        });

        static::deleting(function () {
            throw new LogicException('Un événement du journal des commandes ne peut pas être supprimé.');
        });
    }

    public function commande()
    {
        return $this->belongsTo(Commande::class);
    }

    public function estUnRejet(): bool
    {
        return $this->action === JournalCommandes::REJET;
    }

    public function libelleAction(): string
    {
        return JournalCommandes::LIBELLES_ACTIONS[$this->action] ?? $this->action;
    }
}

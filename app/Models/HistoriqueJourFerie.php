<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Lot JF : journal en ajout seul des jours fériés (avant, après, motif, auteur). */
class HistoriqueJourFerie extends Model
{
    protected $table = 'historique_jours_feries';

    protected $fillable = ['jour_ferie_id', 'annee', 'action', 'avant', 'apres', 'motif', 'effectue_par'];

    protected $casts = [
        'avant' => 'array',
        'apres' => 'array',
    ];

    public function auteur(): BelongsTo
    {
        return $this->belongsTo(User::class, 'effectue_par');
    }
}

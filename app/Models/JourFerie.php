<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Lot JF : jour férié (source de vérité, JF-5). Jamais supprimé : désactivé (JF-2). */
class JourFerie extends Model
{
    protected $table = 'jours_feries';

    protected $fillable = ['date', 'libelle', 'actif', 'cree_par', 'desactive_le', 'desactive_par', 'motif_desactivation'];

    protected $casts = [
        'date' => 'date',
        'actif' => 'boolean',
        'desactive_le' => 'datetime',
    ];

    public function createur(): BelongsTo
    {
        return $this->belongsTo(User::class, 'cree_par');
    }

    public function desactivateur(): BelongsTo
    {
        return $this->belongsTo(User::class, 'desactive_par');
    }
}

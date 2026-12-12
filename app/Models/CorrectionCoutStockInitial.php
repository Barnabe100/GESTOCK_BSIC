<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Journal des corrections exceptionnelles du coût du stock initial (R-03).
 * Ajout seul : une correction enregistrée n'est jamais modifiée ni supprimée.
 */
class CorrectionCoutStockInitial extends Model
{
    protected $table = 'corrections_cout_stock_initial';

    public const UPDATED_AT = null;

    protected $fillable = [
        'article_id', 'article', 'ancien_cout', 'ancien_fige_le', 'nouveau_cout',
        'motif', 'origine', 'effectue_par', 'auteur',
    ];

    protected $casts = [
        'ancien_fige_le' => 'datetime',
    ];

    protected static function booted(): void
    {
        static::updating(fn () => throw new \LogicException('Une correction du coût du stock initial ne peut pas être modifiée.'));
        static::deleting(fn () => throw new \LogicException('Une correction du coût du stock initial ne peut pas être supprimée.'));
    }

    public function articleConcerne()
    {
        return $this->belongsTo(Article::class, 'article_id');
    }

    public function auteurCompte()
    {
        return $this->belongsTo(User::class, 'effectue_par');
    }
}

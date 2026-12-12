<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Journal des régularisations du stock initial (décision d'audit sur les
 * stocks initiaux négatifs). Ajout seul : jamais modifié ni supprimé.
 */
class RegularisationStockInitial extends Model
{
    protected $table = 'regularisations_stock_initial';

    public const UPDATED_AT = null;

    protected $fillable = [
        'article_id', 'article', 'ancien_stock_initial', 'nouveau_stock_initial',
        'motif', 'origine', 'effectue_par', 'auteur',
    ];

    protected static function booted(): void
    {
        static::updating(fn () => throw new \LogicException('Une régularisation du stock initial ne peut pas être modifiée.'));
        static::deleting(fn () => throw new \LogicException('Une régularisation du stock initial ne peut pas être supprimée.'));
    }
}

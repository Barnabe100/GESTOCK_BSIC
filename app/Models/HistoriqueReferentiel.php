<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use LogicException;

/**
 * Lot J et L1 (M-05, A-28) : journal immuable des opérations sensibles sur
 * les référentiels. Une ligne n'est jamais modifiée ni supprimée.
 */
class HistoriqueReferentiel extends Model
{
    public const UPDATED_AT = null;

    protected $table = 'historique_referentiels';

    protected $fillable = ['objet_type', 'objet_id', 'objet_libelle', 'action', 'avant', 'apres', 'motif', 'effectue_par', 'auteur', 'created_at'];

    protected $casts = [
        'avant' => 'array',
        'apres' => 'array',
        'created_at' => 'datetime',
    ];

    public const LIBELLES_OBJETS = [
        'article' => 'Article',
        'categorie' => 'Catégorie',
        'type_article' => 'Type d’article',
        'departement' => 'Département',
        'service' => 'Service',
        'fournisseur' => 'Fournisseur',
    ];

    public const LIBELLES_ACTIONS = [
        'archivage' => 'Archivage',
        'reactivation' => 'Réactivation',
        'modification' => 'Modification',
    ];

    protected static function booted(): void
    {
        static::updating(fn () => throw new LogicException('Le journal des référentiels est immuable.'));
        static::deleting(fn () => throw new LogicException('Le journal des référentiels est immuable.'));
    }

    public function libelleObjet(): string
    {
        return self::LIBELLES_OBJETS[$this->objet_type] ?? $this->objet_type;
    }

    public function libelleAction(): string
    {
        return self::LIBELLES_ACTIONS[$this->action] ?? $this->action;
    }
}

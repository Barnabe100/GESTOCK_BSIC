<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use LogicException;

/**
 * Lot L1 (C6) : journal immuable des opérations sensibles sur les comptes
 * (blocage, déblocage, désactivation, réactivation, réinitialisation du mot
 * de passe). Une ligne n'est jamais modifiée ni supprimée.
 */
class HistoriqueCompte extends Model
{
    public const UPDATED_AT = null;

    protected $table = 'historique_comptes';

    protected $fillable = ['user_id', 'compte_libelle', 'action', 'donnees', 'motif', 'effectue_par', 'auteur', 'created_at'];

    protected $casts = [
        'donnees' => 'array',
        'created_at' => 'datetime',
    ];

    public const LIBELLES_ACTIONS = [
        'blocage' => 'Blocage du compte',
        'deblocage' => 'Déblocage du compte',
        'desactivation' => 'Désactivation du compte',
        'reactivation' => 'Réactivation du compte',
        'reinitialisation_mot_de_passe' => 'Réinitialisation du mot de passe par un administrateur',
        'reinitialisation_par_courriel' => 'Réinitialisation du mot de passe par lien de courriel',
        'modification' => 'Modification des informations du compte',
        'changement_mot_de_passe' => 'Changement du mot de passe par son titulaire',
        'attribution_permission' => 'Attribution d’une permission individuelle',
        'retrait_permission' => 'Retrait d’une permission individuelle',
    ];

    protected static function booted(): void
    {
        static::updating(fn () => throw new LogicException('Le journal des comptes est immuable.'));
        static::deleting(fn () => throw new LogicException('Le journal des comptes est immuable.'));
    }

    public function compte()
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    public function libelleAction(): string
    {
        return self::LIBELLES_ACTIONS[$this->action] ?? $this->action;
    }
}

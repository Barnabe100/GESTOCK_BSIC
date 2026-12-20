<?php

namespace App\Models;

use App\Models\Concerns\AIdentifiantPublic;
use Illuminate\Database\Eloquent\Model;

/**
 * Sauvegarde : une ligne par exécution et par archive (sauvegarde complète).
 * Le manifeste authentifié enregistré à côté de l'archive fait foi.
 */
class Sauvegarde extends Model
{
    use AIdentifiantPublic;

    public const EN_ATTENTE = 'en_attente';
    public const EN_COURS = 'en_cours';
    public const TERMINEE = 'terminee';     // archive écrite, vérification complète non encore réussie
    public const VERIFIEE = 'verifiee';     // vérification complète réussie : exploitable
    public const ECHEC = 'echec';
    public const CORROMPUE = 'corrompue';
    public const SUPPRIMEE = 'supprimee';
    public const ABSENTE = 'absente';       // archive déplacée ou retirée du stockage hors du module

    public const LIBELLES_STATUTS = [
        self::EN_ATTENTE => 'En attente',
        self::EN_COURS => 'En cours',
        self::TERMINEE => 'Terminée, non vérifiée',
        self::VERIFIEE => 'Vérifiée',
        self::ECHEC => 'Échec',
        self::CORROMPUE => 'Corrompue',
        self::SUPPRIMEE => 'Supprimée',
        self::ABSENTE => 'Archive absente du stockage',
    ];

    public const MANUELLE = 'manuelle';
    public const AUTOMATIQUE = 'automatique';

    protected $guarded = ['id'];

    protected $casts = [
        'protegee' => 'boolean',
        'protegee_le' => 'datetime',
        'demarree_le' => 'datetime',
        'terminee_le' => 'datetime',
        'verifiee_standard_le' => 'datetime',
        'verifiee_complete_le' => 'datetime',
        'supprimee_le' => 'datetime',
        'taille' => 'integer',
        'duree_ms' => 'integer',
    ];

    public function politique()
    {
        return $this->belongsTo(SauvegardePolitique::class, 'politique_id');
    }

    public function verifications()
    {
        return $this->hasMany(SauvegardeVerification::class)->orderByDesc('id');
    }

    public function demandeur()
    {
        return $this->belongsTo(User::class, 'demandee_par');
    }

    public function estExploitable(): bool
    {
        return $this->statut === self::VERIFIEE;
    }

    public function libelleStatut(): string
    {
        return self::LIBELLES_STATUTS[$this->statut] ?? $this->statut;
    }

    /** Sauvegarde utilisée par une restauration en attente, approuvée ou en cours. */
    public function estEnUsage(): bool
    {
        return RestaurationDemande::where('sauvegarde_id', $this->id)
            ->whereIn('statut', [RestaurationDemande::EN_ATTENTE, RestaurationDemande::APPROUVEE, RestaurationDemande::EN_COURS])->exists()
            || Restauration::where('sauvegarde_id', $this->id)->where('statut', Restauration::EN_COURS)->exists();
    }
}

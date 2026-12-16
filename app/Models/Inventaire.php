<?php

namespace App\Models;

use App\Models\Concerns\AIdentifiantPublic;
use Illuminate\Database\Eloquent\Model;
use LogicException;

/**
 * Inventaire physique (module Inventaire, D-01).
 *
 * Circuit : Brouillon → En comptage → À valider → Validé ; rejet :
 * À valider → Rejeté → En comptage → À valider ; abandon possible tant que
 * l'inventaire est en Brouillon, En comptage ou Rejeté (jamais « À valider »).
 * Validé et Abandonné sont définitifs.
 *
 * Écritures : uniquement par App\Inventaires\GestionInventaires (transactions,
 * verrous, journal). Un inventaire n'est jamais supprimé.
 */
class Inventaire extends Model
{
    use AIdentifiantPublic;

    public const TYPE_GENERAL = 'GENERAL';
    public const TYPE_PARTIEL = 'PARTIEL';

    public const TYPES = [
        self::TYPE_GENERAL => 'Général',
        self::TYPE_PARTIEL => 'Partiel',
    ];

    public const BROUILLON = 'BROUILLON';
    public const EN_COMPTAGE = 'EN_COMPTAGE';
    public const A_VALIDER = 'A_VALIDER';
    public const REJETE = 'REJETE';
    public const VALIDE = 'VALIDE';
    public const ABANDONNE = 'ABANDONNE';

    public const STATUTS = [
        self::BROUILLON => 'Brouillon',
        self::EN_COMPTAGE => 'En comptage',
        self::A_VALIDER => 'À valider',
        self::REJETE => 'Rejeté',
        self::VALIDE => 'Validé',
        self::ABANDONNE => 'Abandonné',
    ];

    /** Classe Bootstrap du badge de statut. */
    public const BADGES = [
        self::BROUILLON => 'bg-secondary',
        self::EN_COMPTAGE => 'bg-info text-dark',
        self::A_VALIDER => 'bg-warning text-dark',
        self::REJETE => 'bg-danger',
        self::VALIDE => 'bg-success',
        self::ABANDONNE => 'bg-dark',
    ];

    /** Statuts dans lesquels l'inventaire engage ses articles (non clos). */
    public const STATUTS_OUVERTS = [self::BROUILLON, self::EN_COMPTAGE, self::A_VALIDER, self::REJETE];

    public const STATUTS_DEFINITIFS = [self::VALIDE, self::ABANDONNE];

    /** DM-4 : statuts depuis lesquels l'abandon est permis (jamais « À valider »). */
    public const STATUTS_ABANDONNABLES = [self::BROUILLON, self::EN_COMPTAGE, self::REJETE];

    protected $fillable = [
        'reference', 'type', 'libelle', 'date_debut', 'date_fin', 'statut', 'participants',
        'cree_par', 'comptage_demarre_le', 'soumis_par', 'soumis_le', 'valide_par', 'valide_le',
        'abandonne_par', 'abandonne_le',
    ];

    protected $casts = [
        'date_debut' => 'date',
        'date_fin' => 'date',
        'comptage_demarre_le' => 'datetime',
        'soumis_le' => 'datetime',
        'valide_le' => 'datetime',
        'abandonne_le' => 'datetime',
    ];

    protected static function booted(): void
    {
        // Un inventaire validé ou abandonné est définitif.
        static::updating(function (Inventaire $i) {
            if (in_array($i->getOriginal('statut'), self::STATUTS_DEFINITIFS, true)) {
                throw new LogicException('Un inventaire validé ou abandonné ne peut plus être modifié.');
            }
        });

        static::deleting(function () {
            throw new LogicException('Un inventaire ne peut pas être supprimé.');
        });
    }

    public function lignes()
    {
        return $this->hasMany(InventaireLigne::class)->orderBy('article_libelle')->orderBy('id');
    }

    public function historique()
    {
        return $this->hasMany(HistoriqueInventaire::class)->orderBy('id');
    }

    public function createur()
    {
        return $this->belongsTo(User::class, 'cree_par');
    }

    public function soumetteur()
    {
        return $this->belongsTo(User::class, 'soumis_par');
    }

    public function validateur()
    {
        return $this->belongsTo(User::class, 'valide_par');
    }

    public function libelleStatut(): string
    {
        return self::STATUTS[$this->statut] ?? $this->statut;
    }

    public function badgeStatut(): string
    {
        return self::BADGES[$this->statut] ?? 'bg-secondary';
    }

    public function libelleType(): string
    {
        return self::TYPES[$this->type] ?? $this->type;
    }

    public function estOuvert(): bool
    {
        return in_array($this->statut, self::STATUTS_OUVERTS, true);
    }

    public function estAbandonnable(): bool
    {
        return in_array($this->statut, self::STATUTS_ABANDONNABLES, true);
    }

    public function estGeneral(): bool
    {
        return $this->type === self::TYPE_GENERAL;
    }

    /** Sélection d'articles modifiable (inventaire partiel, avant soumission). */
    public function selectionModifiable(): bool
    {
        return $this->type === self::TYPE_PARTIEL && in_array($this->statut, [self::BROUILLON, self::EN_COMPTAGE], true);
    }

    /** Période (et libellé, participants) modifiable avant la soumission. */
    public function enteteModifiable(): bool
    {
        return in_array($this->statut, [self::BROUILLON, self::EN_COMPTAGE], true);
    }

    /** La date du jour est-elle dans la période de comptage ? */
    public function dansLaPeriode(?\DateTimeInterface $jour = null): bool
    {
        $jour = ($jour ? \Carbon\Carbon::instance($jour) : now())->toDateString();

        return $this->date_debut->toDateString() <= $jour && $jour <= $this->date_fin->toDateString();
    }
}

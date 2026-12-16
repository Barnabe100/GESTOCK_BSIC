<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use LogicException;

/**
 * Ligne d'inventaire : un article, son instantané de comptage et le résultat
 * de la validation.
 *
 * - Écart = quantité physique − stock théorique (registre au moment de la
 *   saisie). Positif : surplus ; négatif : manque ; nul : conforme.
 * - Une ligne non comptée n'a ni quantité ni écart : elle n'est jamais
 *   assimilée à une quantité nulle.
 * - Une ligne ayant produit son ajustement est définitive.
 */
class InventaireLigne extends Model
{
    public const NON_COMPTE = 'NON_COMPTE';
    public const COMPTE = 'COMPTE';

    public const STATUTS_COMPTAGE = [
        self::NON_COMPTE => 'Non comptée',
        self::COMPTE => 'Comptée',
    ];

    protected $table = 'inventaire_lignes';

    protected $fillable = [
        'inventaire_id', 'article_id', 'article_engage', 'article_code', 'article_libelle', 'statut_comptage',
        'stock_theorique', 'stock_operationnel', 'ecart_projection', 'dernier_mouvement_id',
        'quantite_physique', 'ecart', 'compte_le', 'compte_par', 'motif_ecart',
        'regularisation_projection', 'motif_regularisation', 'projection_avant_regularisation',
        'projection_apres_regularisation', 'mouvement_id', 'ajustement',
    ];

    protected $casts = [
        'compte_le' => 'datetime',
        'regularisation_projection' => 'boolean',
    ];

    protected static function booted(): void
    {
        static::updating(function (InventaireLigne $l) {
            if ($l->getOriginal('mouvement_id') !== null) {
                throw new LogicException('Une ligne d’inventaire ayant produit son ajustement ne peut plus être modifiée.');
            }
        });

        // Seul le retrait d'une ligne non comptée d'un inventaire ouvert est permis
        // (le journal conserve l'événement) ; jamais une ligne comptée ou close.
        static::deleting(function (InventaireLigne $l) {
            if ($l->statut_comptage !== self::NON_COMPTE || $l->article_engage === null) {
                throw new LogicException('Une ligne d’inventaire comptée ou close ne peut pas être supprimée.');
            }
        });
    }

    public function inventaire()
    {
        return $this->belongsTo(Inventaire::class);
    }

    public function article()
    {
        return $this->belongsTo(Article::class);
    }

    public function compteur()
    {
        return $this->belongsTo(User::class, 'compte_par');
    }

    public function mouvement()
    {
        return $this->belongsTo(MouvementStock::class, 'mouvement_id');
    }

    public function estComptee(): bool
    {
        return $this->statut_comptage === self::COMPTE;
    }

    public function libelleStatutComptage(): string
    {
        return self::STATUTS_COMPTAGE[$this->statut_comptage] ?? $this->statut_comptage;
    }

    /** Nature de l'écart physique : surplus, manque, conforme, ou null si non comptée. */
    public function natureEcart(): ?string
    {
        if (! $this->estComptee()) {
            return null;
        }

        return match (true) {
            $this->ecart > 0 => 'surplus',
            $this->ecart < 0 => 'manque',
            default => 'conforme',
        };
    }
}

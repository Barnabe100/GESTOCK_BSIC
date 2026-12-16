<?php

namespace App\Models;

use App\Inventaires\JournalInventaires;
use Illuminate\Database\Eloquent\Model;
use LogicException;

/**
 * Événement du journal d'un inventaire. Ajout seul : modification et
 * suppression refusées. Écriture uniquement par App\Inventaires\JournalInventaires.
 */
class HistoriqueInventaire extends Model
{
    public const UPDATED_AT = null;

    protected $table = 'historique_inventaires';

    protected $fillable = [
        'inventaire_id', 'inventaire_ligne_id', 'reference', 'action', 'statut_avant', 'statut_apres',
        'article_id', 'article', 'valeur_avant', 'valeur_apres', 'motif', 'effectue_par', 'auteur', 'created_at',
    ];

    protected $casts = [
        'valeur_avant' => 'array',
        'valeur_apres' => 'array',
        'created_at' => 'datetime',
    ];

    protected static function booted(): void
    {
        static::updating(function () {
            throw new LogicException('Un événement du journal des inventaires ne peut pas être modifié.');
        });

        static::deleting(function () {
            throw new LogicException('Un événement du journal des inventaires ne peut pas être supprimé.');
        });
    }

    public function inventaire()
    {
        return $this->belongsTo(Inventaire::class);
    }

    public function libelleAction(): string
    {
        return JournalInventaires::LIBELLES[$this->action] ?? $this->action;
    }

    public function estUnRejet(): bool
    {
        return $this->action === JournalInventaires::REJET;
    }

    /** Libellés lisibles des valeurs journalisées. */
    public const LIBELLES_VALEURS = [
        'quantite_physique' => 'quantité physique',
        'stock_theorique' => 'stock théorique',
        'stock_operationnel' => 'stock opérationnel',
        'stock_disponible' => 'stock disponible',
        'stock_registre' => 'stock du registre',
        'ecart' => 'écart',
        'ecart_projection' => 'écart disponible / registre',
        'compte_le' => 'compté le',
        'periode' => 'période',
        'libelle' => 'libellé',
        'date_debut' => 'début',
        'date_fin' => 'fin',
        'comptees' => 'comptés',
        'non_comptees' => 'non comptés',
        'ecarts_positifs' => 'écarts positifs',
        'ecarts_negatifs' => 'écarts négatifs',
        'ecarts_nuls' => 'écarts nuls',
        'quantite_excedentaire' => 'quantité excédentaire',
        'quantite_manquante' => 'quantité manquante',
        'incoherences_projection' => 'écarts disponible / registre',
        'regularisations_demandees' => 'régularisations demandées',
        'ecarts_sans_motif' => 'écarts sans motif',
        'mouvement' => 'mouvement n°',
        'mouvements' => 'mouvements',
        'regularisations' => 'régularisations',
    ];

    /** Valeur lisible (avant ou après) pour l'affichage du journal. */
    public static function formater(?array $valeur): string
    {
        if ($valeur === null || $valeur === []) {
            return '';
        }

        return collect($valeur)->map(function ($v, $k) {
            if (is_array($v)) {
                $v = array_is_list($v) ? implode(', ', $v) : json_encode($v, JSON_UNESCAPED_UNICODE);
            } elseif (is_bool($v)) {
                $v = $v ? 'oui' : 'non';
            } elseif ($v === null) {
                $v = '—';
            }

            return (self::LIBELLES_VALEURS[$k] ?? str_replace('_', ' ', (string) $k)).' : '.$v;
        })->implode(' ; ');
    }
}

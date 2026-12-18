<?php

namespace App\Models;

use App\Stock\OrigineMouvement;
use App\Stock\Protection\GardeEcrituresStock;
use App\Stock\Protection\RequeteMouvementStock;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class MouvementStock extends Model
{
    use HasFactory;

    protected $fillable = [

        'article_id',
        'user_id',
        'type',
        'quantite',
        'motif',
        'date_mouvement',
        'prix_unitaire',
        'source_type',
        'source_id',
        'reference_source',
        // Module Inventaire : sens d'un ajustement et ligne d'inventaire d'origine.
        'sens',
        'inventaire_ligne_id',

    ];

    /** Sens d'un ajustement d'inventaire. */
    public const SENS_SURPLUS = '+';
    public const SENS_MANQUE = '-';

    /**
     * Correctif final D2 : contrôles d'intégrité de l'origine (relation
     * polymorphique applicative, sans clé étrangère SQL).
     * - type d'origine connu ;
     * - pour une origine liée à une entité (demande, commande) : identifiant
     *   interne et référence métier obligatoires, source existante ;
     * - origine non modifiable une fois enregistrée (traçabilité).
     */
    protected static function booted(): void
    {
        // H2d : enregistré AVANT le gel du coût, pour qu'une création refusée
        // n'ait aucun effet de bord : un mouvement n'est créé que par
        // RegistreStock (autorisation à usage unique, consommée à l'insertion).
        static::creating(fn (MouvementStock $m) => GardeEcrituresStock::creationMouvement($m));

        // R-03 : le premier mouvement d'un article fige le coût de son stock initial.
        static::creating(function (MouvementStock $m) {
            if ($m->article_id !== null) {
                \App\Stock\CoutStockInitial::figerAuPremierMouvement((int) $m->article_id);
            }
        });

        static::saving(function (MouvementStock $m) {
            // Module Inventaire : un sens n'existe que pour un ajustement.
            if ($m->sens !== null && ($m->type !== 'AJUSTEMENT' || ! in_array($m->sens, [self::SENS_SURPLUS, self::SENS_MANQUE], true))) {
                throw new \LogicException('Sens de mouvement invalide : réservé aux ajustements (+ ou -).');
            }

            if ($m->source_type === null) {
                if ($m->source_id !== null || $m->reference_source !== null) {
                    throw new \LogicException('Origine de mouvement incomplète : type d’origine manquant.');
                }

                return;
            }

            if (! OrigineMouvement::estConnu($m->source_type)) {
                throw new \LogicException("Type d'origine de mouvement inconnu : {$m->source_type}.");
            }

            if (OrigineMouvement::aUneEntiteSource($m->source_type)) {
                $classe = OrigineMouvement::SOURCES[$m->source_type];
                if ($m->source_id === null || blank($m->reference_source) || ! $classe::whereKey($m->source_id)->exists()) {
                    throw new \LogicException('Origine de mouvement invalide : source introuvable ou référence manquante.');
                }
            } elseif ($m->source_id !== null) {
                throw new \LogicException('Cette origine de mouvement ne désigne aucune entité source.');
            }
        });

        static::updating(function (MouvementStock $m) {
            foreach (['source_type', 'source_id', 'reference_source'] as $champ) {
                if ($m->isDirty($champ) && $m->getOriginal($champ) !== null) {
                    throw new \LogicException('L’origine d’un mouvement de stock ne peut pas être modifiée.');
                }
            }
        });

        // H2d : journal immuable (après la garde d'origine ci-dessus, dont le
        // message est conservé). Le constructeur de requêtes refuse aussi les
        // écritures sans événements (saveQuietly, opérations de masse).
        static::updating(fn () => GardeEcrituresStock::refuserMouvementImmuable('modification'));
        static::deleting(fn () => GardeEcrituresStock::refuserMouvementImmuable('suppression'));
    }

    /** H2d : constructeur de requêtes gardé (création par RegistreStock seul, ni modification ni suppression). */
    public function newEloquentBuilder($query): RequeteMouvementStock
    {
        return new RequeteMouvementStock($query);
    }

    /** Entité source (demande, commande), ou null si l'origine n'en désigne pas ou n'est plus accessible. */
    public function source()
    {
        $classe = OrigineMouvement::SOURCES[$this->source_type] ?? null;

        return $classe && $this->source_id ? $classe::find($this->source_id) : null;
    }

    /** Variation signée du stock produite par ce mouvement (0 pour un ancien ajustement sans sens). */
    public static function variation(string $type, ?string $sens, int $quantite): int
    {
        return match ($type) {
            'ENTREE' => $quantite,
            'SORTIE', 'REBUT' => -$quantite,
            'AJUSTEMENT' => match ($sens) {
                self::SENS_SURPLUS => $quantite,
                self::SENS_MANQUE => -$quantite,
                default => 0,
            },
            default => 0,
        };
    }

    public function article()
    {
        return $this->belongsTo(
            Article::class
        );
    }

    public function user()
    {
        return $this->belongsTo(
            User::class
        );
    }
}

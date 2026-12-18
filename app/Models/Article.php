<?php

namespace App\Models;

use App\Stock\Protection\GardeEcrituresStock;
use App\Stock\Protection\RequeteArticle;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class Article extends Model
{
    use HasFactory;
    protected $fillable = [
        'code',
        'libelle',
        'prix_unitaire',
        'stock_initial',
        'stock_disponible',
        'stock_securite',
        'archiver',
        'categorie_id',
        'type_article_id',
    ];

    protected $casts = [
        'parametre_le' => 'datetime',
        'cout_stock_initial_fige_le' => 'datetime',
    ];

    /**
     * Anomalie A : le premier paramétrage complet (prix, stock initial et stock
     * de sécurité renseignés) est mémorisé une fois pour toutes dans
     * `parametre_le`. Il n'est jamais effacé par l'application.
     */
    protected static function booted(): void
    {
        static::saving(function (Article $article) {
            if ($article->parametre_le === null && $article->estCompletementParametre()) {
                $article->parametre_le = now();
            }

            if ($article->isDirty('parametre_le') && $article->getOriginal('parametre_le') !== null) {
                $article->parametre_le = $article->getOriginal('parametre_le');
            }

            // R-03 : une fois figé, le coût du stock initial ne change que par
            // une correction exceptionnelle (autorisée, motivée, journalisée).
            // H2d (D-5) : la correction est reconnue par l'autorisation à usage
            // unique de nature « correction » ouverte par CoutStockInitial::corriger
            // pour CET article (ancien drapeau correctionEnCours supprimé).
            if ($article->getOriginal('cout_stock_initial_fige_le') !== null
                && $article->isDirty(['cout_stock_initial', 'cout_stock_initial_fige_le'])
                && ! \App\Stock\CoutStockInitial::correctionAutorisee($article)) {
                throw new \LogicException('Le coût du stock initial est figé : seule une correction exceptionnelle peut le modifier.');
            }

            // Décision d'audit : aucune nouvelle saisie d'un stock initial négatif
            // (formulaires, traitements, imports) ; un stock initial négatif
            // existant ne change que par la régularisation tracée, qui écrit par
            // RegistreStock (H2c-6), hors de ce modèle. H2d (D-4) : l'ancien
            // drapeau d'exemption RegularisationStockInitial::enCours, plus
            // jamais positionné depuis H2c-6, est supprimé.
            if ($article->isDirty('stock_initial')) {
                if ((int) $article->stock_initial < 0) {
                    throw \Illuminate\Validation\ValidationException::withMessages(['stock_initial' => 'Le stock initial ne peut pas être négatif.']);
                }
                if ($article->exists && (int) $article->getOriginal('stock_initial') < 0) {
                    throw \Illuminate\Validation\ValidationException::withMessages(['stock_initial' => 'Stock initial négatif existant : sa correction passe par la régularisation tracée.']);
                }
            }

            // H2d : après les gardes ci-dessus (messages conservés), aucune
            // écriture des quantités ni du coût du stock initial par le modèle,
            // sauf création à stock nul et correction par CoutStockInitial.
            GardeEcrituresStock::enregistrementArticle($article);
        });
    }

    /**
     * H2d : constructeur de requêtes gardé, point de passage de toutes les
     * écritures Eloquent (événements activés ou non). Les quantités ne
     * s'écrivent que par RegistreStock, le coût du stock initial que par
     * CoutStockInitial.
     */
    public function newEloquentBuilder($query): RequeteArticle
    {
        return new RequeteArticle($query);
    }

    /** Valeurs ACTUELLES complètes (prix, stock initial, stock de sécurité). */
    public function estCompletementParametre(): bool
    {
        return $this->prix_unitaire !== null
            && $this->stock_initial !== null
            && $this->stock_securite !== null;
    }

    /**
     * D2 et anomalie A (décisions validées) : articles proposés aux demandeurs.
     *
     * Un article est éligible dès qu'il a été correctement paramétré AU MOINS
     * UNE FOIS (`parametre_le` renseigné) et tant qu'il n'est pas archivé.
     * Ni le stock actuel (même nul) ni le prix actuel (même effacé) ne retirent
     * l'éligibilité ; le contrôle réel du stock a lieu à la livraison.
     */
    public function scopeEligiblesCatalogue($query)
    {
        return $query->where('archiver', 0)->whereNotNull('parametre_le');
    }

    public function estEligibleCatalogue(): bool
    {
        return ! $this->archiver && $this->parametre_le !== null;
    }

    public function categorie()
    {
        return $this->belongsTo(Categorie::class);
    }

    public function typeArticle()
    {
        return $this->belongsTo(TypeArticle::class);
    }

    // public function commandes()
    // {
    //     return $this->belongsToMany(Commande::class)
    //         ->withPivot('quantite', 'archiver')
    //         ->withTimestamps();
    // }

    public function demandes()
    {
        return $this->belongsToMany(Demande::class)
            ->withPivot('quantite', 'archiver')
            ->withTimestamps();
    }

    public function commandes()
    {
        return $this->hasMany(ArticleCommande::class);
    }

    public function mouvements()
    {
        return $this->hasMany(MouvementStock::class);
    }


    /**
     * CMUP courant (coût moyen unitaire pondéré permanent, à la date du jour),
     * calculé par App\Etats\Valorisation comme dans les états : stock initial
     * au prix de la fiche, puis recalcul à chaque entrée valorisée. Null si le
     * CMUP n'est pas déterminable (prix manquant), jamais un zéro inventé.
     */
    public function getCmpAttribute(): ?float
    {
        return \App\Etats\Valorisation::cmupPresente(
            \App\Etats\Valorisation::pour([$this])->cmupA((int) $this->id, now()->toDateString())
        );
    }



    public function mouvementsStock()
    {
        return $this->hasMany(
            MouvementStock::class
        );
    }
}

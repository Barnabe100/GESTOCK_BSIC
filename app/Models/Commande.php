<?php

namespace App\Models;

use App\Models\Concerns\AIdentifiantPublic;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class Commande extends Model
{
    use HasFactory;
    use AIdentifiantPublic;

    protected $fillable = [
        'numero_bon_commande',
        'num_facture_proforma',
        'date',
        'libelle',
        'montant',
        'statut',
        'validation',
        'livraison',
        'date_livraison',
        'archiver',
        'fournisseur_id',
        'soumise_par',
        'soumise_le',
        'validee_par',
        'validee_le',
    ];

    protected $casts = [
        'archiver' => 'boolean',
        'validation' => 'boolean',
        'livraison' => 'boolean',
    ];

    public function fournisseur()
    {
        return $this->belongsTo(Fournisseur::class);
    }

    // public function articles()
    // {
    //     return $this->belongsToMany(Article::class)
    //         ->withPivot('quantite', 'archiver')
    //         ->withTimestamps();
    // }

    public function articles()
    {
        return $this->hasMany(ArticleCommande::class);
    }

    // public function articles()
    // {
    //     return $this->belongsToMany(
    //         Article::class
    //     )

    //         ->withPivot([

    //             //'libelle',
    //             'quantite',

    //             'quantite_livree',

    //             'quantite_restante'

    //         ]);
    // }

    /** Lot C : journal des décisions (ajout seul). */
    public function historique()
    {
        return $this->hasMany(HistoriqueCommande::class)->orderBy('id');
    }

    public const STATUT_PREPARATION = 'En préparation';

    public const STATUT_PRETE = 'Prête pour validation';

    /**
     * C1 : commandes visibles par un utilisateur, filtre serveur commun à la
     * liste, au détail et aux exports.
     * - sans l'accès au module (Consultant) : commandes entièrement réceptionnées ;
     * - accès au module sans droit de préparation (Validateur commande) : jamais
     *   une commande « En préparation » (brouillon, ou retournée après rejet) ;
     * - préparation (Gestionnaire, SuperAdmin) : toutes.
     */
    public function scopeVisiblesPour($query, ?User $user)
    {
        if (! $user || ! \App\Autorisation\Capacites::autorise($user, 'acceder-commandes')) {
            return $query->where('livraison', 1);
        }

        if (! \App\Autorisation\Capacites::autorise($user, 'preparer-commandes')) {
            return $query->where('statut', '!=', self::STATUT_PREPARATION);
        }

        return $query;
    }

    public function estVisiblePar(?User $user): bool
    {
        return static::whereKey($this->getKey())->visiblesPour($user)->exists();
    }

    /** Q2 (décision validée) : en-tête et lignes modifiables seulement « En préparation ». */
    public function estModifiable(): bool
    {
        return $this->statut === self::STATUT_PREPARATION && ! $this->validation;
    }

    public function scopeActif($query)
    {
        return $query->where('archiver', 0);
    }

    public function getMontantUtiliseAttribute()
    {
        return $this->articles->sum(function ($ligne) {
            return $ligne->quantite * $ligne->prix_unitaire;
        });
    }

    public function getResteAttribute()
    {
        return $this->montant - $this->montant_utilise;
    }
}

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

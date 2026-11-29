<?php

namespace App\Models;

use App\Models\Concerns\AIdentifiantPublic;

use Illuminate\Database\Eloquent\Model;

class ArticleCommande extends Model
{
    use AIdentifiantPublic;
    protected $table = 'article_commande';

    protected $fillable = [
        'commande_id',
        'article_id',
        'quantite',
        'prix_unitaire',
        'quantite_livree',
        'quantite_restante',
    ];

    public function commande()
    {
        return $this->belongsTo(Commande::class);
    }

    public function article()
    {
        return $this->belongsTo(Article::class);
    }
}

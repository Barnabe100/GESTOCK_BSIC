<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class Categorie extends Model
{
    use HasFactory;

    protected $fillable = [
        // Lot F : 'code' retiré de l'affectation de masse : plus jamais saisi ni
        // écrit par l'application (colonne facultative, anciens codes conservés).
        'libelle',
        'description',
        'archiver'
    ];

    public function articles()
    {
        return $this->hasMany(Article::class);
    }
}

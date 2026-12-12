<?php

namespace App\Etats;

use App\Models\Article;
use Illuminate\Support\Collection;

/**
 * Données de l'état « stock par article », communes au PDF et à l'Excel.
 * Périmètre inchangé (articles non archivés) ; tri par catégorie puis par
 * intitulé (App\Etats\Classement).
 */
final class EtatsArticles
{
    /** @return Collection<int, Article> */
    public static function stockParArticle(): Collection
    {
        $articles = Article::with('categorie')->where('archiver', 0)->get()->values();
        $cles = array_map(fn (Article $a) => ['categorie' => $a->categorie->libelle ?? null, 'article' => $a->libelle, 'i' => $a], $articles->all());

        return collect(Classement::trierLignes($cles))->pluck('i')->values();
    }

    /** « Critique » si le stock disponible ne dépasse pas le stock de sécurité (règle existante). */
    public static function etatStock(Article $article): string
    {
        return $article->stock_disponible <= $article->stock_securite ? 'Critique' : 'Disponible';
    }
}

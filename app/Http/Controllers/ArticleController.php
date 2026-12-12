<?php

namespace App\Http\Controllers;

use App\Models\Article;
use App\Models\Categorie;
use Illuminate\Http\Request;
use App\Exports\ArticlesExport;
use Maatwebsite\Excel\Facades\Excel;
use App\Models\MouvementStock;
use App\Models\TypeArticle;

class ArticleController extends Controller
{
    public function index()
    {
        $articles = Article::with(
            'categorie',
            'typeArticle'
        )
            ->where('archiver', 0)
            ->latest()
            ->get();


        return view('articles.index', compact('articles'));
    }

    public function create()
    {
        $categories = Categorie::where('archiver', 0)->get();
        $typeArticles = TypeArticle::where('archiver', 0)->get();
        return view('articles.create', compact('categories', 'typeArticles'));
    }

    public function store(Request $request)
    {
        $request->validate([
            'code' => 'required|unique:articles',
            'libelle' => 'required',
            'prix_unitaire' => 'nullable|numeric',
            'stock_disponible' => 'nullable|integer',
            'stock_securite' => 'nullable|integer',
            'categorie_id' => 'required|exists:categories,id',
            'type_article_id' => 'required|exists:type_articles,id',
        ]);

        Article::create([
            'code' => $request->code,
            'libelle' => $request->libelle,
            'prix_unitaire' => $request->prix_unitaire,
            'stock_initial' => 0,
            'stock_disponible' => $request->stock_disponible ?? 0,
            'stock_securite' => $request->stock_securite ?? 0,
            'categorie_id' => $request->categorie_id,
            'type_article_id' => $request->type_article_id,
        ]);

        return redirect()
            ->route('articles.index')
            ->with(
                'success',
                'Article créé avec succès'
            );
    }

    public function show($id)
    {
        $article = Article::with(
            'categorie',
            'typeArticle'
        )->findOrFail($id);
        return view('articles.show', compact('article'));
    }

    public function edit($id)
    {
        $article = Article::findOrFail($id);
        $typeArticles = TypeArticle::where('archiver', 0)->get();
        $categories = Categorie::where('archiver', 0)->get();

        return view('articles.edit', compact('article', 'categories', 'typeArticles'));
    }

    /*public function update(Request $request, $id)
    {
        $request->validate([
            'code' => 'required',
            'libelle' => 'required',
            'prix_unitaire' => 'required|numeric',
            'stock_disponible' => 'required|integer',
            'stock_securite' => 'required|integer',
            'categorie_id' => 'required|exists:categories,id',
            'type_article_id' => 'required|exists:type_articles,id',
        ]);

        $article = Article::findOrFail($id);

        $article->update([
            'code' => $request->code,
            'libelle' => $request->libelle,
            'prix_unitaire' => $request->prix_unitaire,
            'stock_disponible' => $request->stock_disponible,
            'stock_securite' => $request->stock_securite,
            'categorie_id' => $request->categorie_id,
            'type_article_id' => $request->type_article_id,
        ]);

        return redirect()->route('articles.index')
            ->with('success', 'Article modifié avec succès');
    }*/


    public function update(Request $request, $id)
    {
        $article = Article::findOrFail($id);

        // Mise à jour depuis le popup Stock
        if ($request->has('stock_initial')) {

            // R-03 : le prix saisi ici est le prix ACTUEL de la fiche ; il ne
            // modifie jamais un coût de stock initial déjà figé.
            $ancienStockInitial = (int) ($article->stock_initial ?? 0);

            // Stock initial négatif interdit ; une valeur négative existante ne se
            // modifie que par la régularisation tracée (motif, auteur, journal).
            $request->validate([
                'stock_initial' => ['nullable', 'integer', function ($attribut, $valeur, $echec) use ($ancienStockInitial) {
                    if ($valeur === null || $valeur === '' || (int) $valeur === $ancienStockInitial) {
                        return;
                    }
                    if ((int) $valeur < 0) {
                        $echec('Le stock initial ne peut pas être négatif.');
                    } elseif ($ancienStockInitial < 0) {
                        $echec('Stock initial négatif existant : sa correction passe par la régularisation tracée (fiche article).');
                    }
                }],
            ], ['stock_initial.integer' => 'Le stock initial doit être un nombre entier.']);

            $article->update([

                'prix_unitaire'    => $request->prix_unitaire,

                'stock_initial'    => $request->stock_initial,

                'stock_disponible' => $request->stock_disponible,

                'stock_securite'   => $request->stock_securite,

            ]);

            \App\Stock\CoutStockInitial::figerAuParametrage($article, $ancienStockInitial);

            return redirect()
                ->route('articles.index')
                ->with('success', 'Stock paramétré avec succès.');
        }

        // Modification classique de l'article

        $request->validate([

            'code' => 'required',

            'libelle' => 'required',

            'categorie_id' => 'required|exists:categories,id',

            'type_article_id' => 'required|exists:type_articles,id',

        ]);

        $article->update([

            'code' => $request->code,

            'libelle' => $request->libelle,

            'categorie_id' => $request->categorie_id,

            'type_article_id' => $request->type_article_id,

        ]);

        return redirect()
            ->route('articles.index')
            ->with('success', 'Article modifié avec succès.');
    }

    public function destroy($id)
    {
        $article = Article::findOrFail($id);

        $article->update([
            'archiver' => 1
        ]);

        return redirect()->route('articles.index')
            ->with('success', 'Article archivé avec succès');
    }

    public function miseRebut(
        Request $request,
        $id
    ) {
        $request->validate([

            'quantite' =>

            'required|integer|min:1',

            'motif' =>

            'required',

            'date_rebut' =>

            'required|date'

        ]);


        $article =

            Article::findOrFail(
                $id
            );


        if (
            $article
            ->stock_disponible
            <
            $request->quantite
        ) {
            return back()->with(

                'error',

                'Stock insuffisant'

            );
        }


        $article->decrement(

            'stock_disponible',

            $request->quantite

        );


        MouvementStock::create([

            'article_id' =>

            $article->id,

            'user_id' =>

            auth()->id(),

            'type' =>

            'REBUT',

            // Correctif final D2 : origine générique (pas d'entité source).
            'source_type' => \App\Stock\OrigineMouvement::MISE_AU_REBUT,

            'quantite' =>

            $request->quantite,

            'motif' =>

            $request->motif,

            'date_mouvement' =>

            $request->date_rebut

        ]);


        return back()->with(

            'success',

            'Article mis au rebut'

        );
    }



    //Export Excel
    public function exportExcel()
    {
        return Excel::download(
            new ArticlesExport,
            'articles.xlsx'
        );
    }

    //Export CSV
    public function exportCsv()
    {
        return Excel::download(
            new ArticlesExport,
            'articles.csv'
        );
    }
}

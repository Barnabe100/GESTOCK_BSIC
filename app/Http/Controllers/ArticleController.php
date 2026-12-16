<?php

namespace App\Http\Controllers;

use App\Articles\CodificationArticle;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

use App\Models\Article;
use App\Models\Categorie;
use Illuminate\Http\Request;
use App\Exports\ArticlesExport;
use Maatwebsite\Excel\Facades\Excel;
use App\Models\MouvementStock;
use App\Models\TypeArticle;
use App\Inventaires\PlancherComptage;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Support\Facades\DB;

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
            'libelle' => 'required',
            'prix_unitaire' => 'nullable|numeric',
            'stock_disponible' => 'nullable|integer',
            'stock_securite' => 'nullable|integer',
            'categorie_id' => 'required|exists:categories,id',
            // E5 : type existant et non archivé (il donne le préfixe du code).
            'type_article_id' => ['required', Rule::exists('type_articles', 'id')->where('archiver', 0)],
        ]);

        // E5 : code = code du type + « _ » + suffixe, contrôlé côté serveur
        // (préfixe, suffixe obligatoire et au bon format, unicité).
        [$code, $erreurs] = CodificationArticle::construire(
            TypeArticle::find($request->type_article_id),
            $request->input('code_suffixe'),
            $request->input('code')
        );
        if ($erreurs) {
            throw ValidationException::withMessages($erreurs);
        }

        Article::create([
            'code' => $code,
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
        $article = Article::with('typeArticle')->findOrFail($id);
        // E5 : le type actuel reste proposé même s'il a été archivé (sinon la
        // liste en sélectionnerait un autre et imposerait une recodification).
        $typeArticles = TypeArticle::where('archiver', 0)->orWhere('id', $article->type_article_id)->get();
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

        $typeInchange = (int) $request->type_article_id === (int) $article->type_article_id;

        $request->validate([

            'libelle' => 'required',

            'categorie_id' => 'required|exists:categories,id',

            // E5 : nouveau type existant et non archivé ; le type actuel reste
            // accepté tel quel (aucune modification imposée par un archivage).
            'type_article_id' => ['required', $typeInchange
                ? Rule::exists('type_articles', 'id')
                : Rule::exists('type_articles', 'id')->where('archiver', 0)],

        ]);

        // E5 : le code n'est jamais réécrit automatiquement. Sans saisie de code
        // et sans changement de type, le code actuel (même ancien, non
        // conforme) est conservé ; sinon le code final est recontrôlé selon le
        // type choisi (préfixe, format, unicité hors cet article).
        $code = $article->code;
        $saisieCode = $request->has('code_suffixe') || $request->has('code');
        if ($saisieCode || ! $typeInchange) {
            [$code, $erreurs] = CodificationArticle::construire(
                TypeArticle::find($request->type_article_id),
                $request->has('code_suffixe') ? $request->input('code_suffixe') : null,
                $request->input('code'),
                $article->id
            );
            if ($erreurs) {
                throw ValidationException::withMessages($erreurs);
            }
        }

        $article->update([

            'code' => $code,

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

    /**
     * Mise au rebut (E-01, module Inventaire) : transaction, verrou de
     * l'article, décrément conditionnel (jamais de stock négatif) et
     * mouvement écrits ensemble ; date refusée si elle précède le comptage
     * d'inventaire de l'article. Contrôles, messages et mouvement inchangés.
     */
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

        return DB::transaction(function () use ($request, $id) {
            $article = Article::whereKey($id)->lockForUpdate()->firstOrFail();
            $quantite = (int) $request->quantite;

            if ($article->stock_disponible < $quantite) {
                return back()->with('error', 'Stock insuffisant');
            }

            if ($refus = app(PlancherComptage::class)->refus([$article->id], $request->date_rebut, [$article->id => $article->libelle])) {
                return back()->with('error', $refus);
            }

            $decremente = Article::whereKey($article->id)
                ->where('stock_disponible', '>=', $quantite)
                ->decrement('stock_disponible', $quantite);

            if ($decremente !== 1) {
                throw new HttpResponseException(back()->with('error', 'Stock insuffisant'));
            }

            MouvementStock::create([
                'article_id' => $article->id,
                'user_id' => auth()->id(),
                'type' => 'REBUT',
                // Correctif final D2 : origine générique (pas d'entité source).
                'source_type' => \App\Stock\OrigineMouvement::MISE_AU_REBUT,
                'quantite' => $quantite,
                'motif' => $request->motif,
                'date_mouvement' => $request->date_rebut,
            ]);

            return back()->with('success', 'Article mis au rebut');
        }, 3);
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

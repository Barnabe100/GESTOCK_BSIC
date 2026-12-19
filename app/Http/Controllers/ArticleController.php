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
use App\Models\TypeArticle;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Support\Facades\DB;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use App\Stock\RegistreStock;
use App\Stock\Registre\OrigineOperation;
use App\Stock\Registre\StockInsuffisant;
use App\Stock\Registre\DateHorsChronologie;
use App\Stock\Registre\RefusStockInitial;

class ArticleController extends Controller
{
    public function index()
    {
        $articles = Article::with(
            'categorie',
            'typeArticle'
        )
            // H2b : signale dans la fenêtre « Stock » un stock initial verrouillé.
            ->withCount('mouvements')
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

        // H2b (C-01) : à la création, le stock disponible vaut 0, comme le stock
        // initial ; il n'évolue ensuite que par les mouvements. Une valeur
        // transmise (requête directe) est refusée explicitement, sauf 0.
        if ($request->filled('stock_disponible') && (string) $request->input('stock_disponible') !== '0') {
            $erreurs['stock_disponible'] = self::MESSAGE_STOCK_DISPONIBLE_CREATION;
        }
        if ($erreurs) {
            throw ValidationException::withMessages($erreurs);
        }

        // H2c-6 : création par RegistreStock, toujours à stock initial et stock
        // disponible nuls (H2b), dans une transaction (3 tentatives ; nouvelle
        // instance du registre à chaque tentative).
        DB::transaction(fn () => (new RegistreStock())->creerArticle([
            'code' => $code,
            'libelle' => $request->libelle,
            'prix_unitaire' => $request->prix_unitaire,
            'stock_securite' => $request->stock_securite ?? 0,
            'categorie_id' => $request->categorie_id,
            'type_article_id' => $request->type_article_id,
        ]), 3);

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
            return $this->parametrerStock($request, (int) $article->id);
        }

        // Modification classique de l'article

        // H2b : le stock disponible n'est jamais modifiable, y compris par un
        // champ injecté dans ce formulaire (valeur identique : sans effet).
        if (self::stockDisponibleModifie($request, (int) $article->stock_disponible)) {
            throw ValidationException::withMessages(['stock_disponible' => self::MESSAGE_STOCK_DISPONIBLE_NON_MODIFIABLE]);
        }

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

        // L1 (M-05, A-28) : modification journalisée (libellé, code, rattachements).
        $avantModification = $article->only(['code', 'libelle', 'categorie_id', 'type_article_id']);
        $article->update([

            'code' => $code,

            'libelle' => $request->libelle,

            'categorie_id' => $request->categorie_id,

            'type_article_id' => $request->type_article_id,

        ]);
        app(\App\Parametrage\JournalReferentiels::class)->consignerModification($article, 'article', $avantModification, ['code', 'libelle', 'categorie_id', 'type_article_id']);

        return redirect()
            ->route('articles.index')
            ->with('success', 'Article modifié avec succès.');
    }

    public const MESSAGE_STOCK_DISPONIBLE_CREATION = 'Le stock disponible ne peut pas être saisi à la création : il vaut 0 et n’évolue que par les mouvements de stock (réception, livraison, mise au rebut, inventaire).';

    public const MESSAGE_STOCK_DISPONIBLE_NON_MODIFIABLE = 'Le stock disponible n’est pas modifiable dans le paramétrage : il n’évolue que par les mouvements de stock (réception, livraison, mise au rebut, inventaire). Pour corriger un écart, réalisez un inventaire.';

    public const MESSAGE_STOCK_INITIAL_MOUVEMENTS = 'Le stock initial ne peut plus être modifié : l’article a déjà des mouvements de stock. Une correction passe par un inventaire (ajustement tracé).';

    /**
     * H2b : vrai si la requête transmet un stock disponible autre que la
     * valeur enregistrée (y compris une valeur non entière). Champ absent ou
     * vide, ou valeur identique : faux (sans effet).
     */
    private static function stockDisponibleModifie(Request $request, int $enregistre): bool
    {
        if (! $request->filled('stock_disponible')) {
            return false;
        }

        return filter_var(trim((string) $request->input('stock_disponible')), FILTER_VALIDATE_INT) !== $enregistre;
    }

    /**
     * H2b (C-01) : fenêtre « Stock » du paramétrage.
     *
     * - stock_disponible : jamais écrit depuis la requête ; une valeur
     *   différente de la valeur enregistrée est refusée explicitement (P-D6),
     *   une valeur identique est sans effet ;
     * - stock_initial : modifiable seulement si l'article n'a aucun mouvement
     *   ET si son stock disponible est égal à son stock initial actuel (P-D7) ;
     *   le stock disponible suit alors la nouvelle valeur dans la même écriture
     *   (ouverture cohérente, pas un réalignement d'écart). Sinon : refus, et
     *   correction par inventaire. Aucun réalignement automatique ;
     * - prix unitaire et stock de sécurité : modifiables comme avant ; un champ
     *   vide de stock initial ou de stock de sécurité conserve la valeur actuelle ;
     * - transaction et verrou de l'article (plus de mise à jour perdue face à
     *   une livraison ou une réception simultanée) ; aucun mouvement créé.
     */
    private function parametrerStock(Request $request, int $id)
    {
        $request->validate([
            'stock_initial' => ['nullable', 'integer'],
            'stock_disponible' => ['nullable', 'integer'],
            'prix_unitaire' => ['nullable', 'numeric'],
            'stock_securite' => ['nullable', 'integer'],
        ], [
            'stock_initial.integer' => 'Le stock initial doit être un nombre entier.',
            'stock_disponible.integer' => 'Le stock disponible doit être un nombre entier.',
            'prix_unitaire.numeric' => 'Le prix unitaire doit être un nombre.',
            'stock_securite.integer' => 'Le stock de sécurité doit être un nombre entier.',
        ]);

        return DB::transaction(function () use ($request, $id) {
            // H2c-6 : verrou et écriture du stock initial par RegistreStock
            // (nouvelle instance à chaque tentative).
            $registre = new RegistreStock();
            $article = $registre->verrouiller([$id])->get($id)
                ?? throw (new ModelNotFoundException())->setModel(Article::class, [$id]);
            $ancienStockInitial = (int) $article->stock_initial;
            $disponible = (int) $article->stock_disponible;

            // Règle 1 : stock disponible non modifiable (valeur identique : sans effet).
            if (self::stockDisponibleModifie($request, $disponible)) {
                throw ValidationException::withMessages(['stock_disponible' => self::MESSAGE_STOCK_DISPONIBLE_NON_MODIFIABLE]);
            }

            // Règle 2 : stock initial. Les contrôles H2b (négatif, négatif
            // existant, mouvements — relus sous verrou —, divergence) et
            // l'écriture conjointe du stock initial et du stock disponible sont
            // faits par le registre ; ses refus reçoivent les messages d'origine.
            $nouveauStockInitial = $request->filled('stock_initial') ? (int) $request->input('stock_initial') : $ancienStockInitial;
            if ($nouveauStockInitial !== $ancienStockInitial) {
                try {
                    $registre->definirStockInitial($article->id, $nouveauStockInitial);
                } catch (RefusStockInitial $e) {
                    throw ValidationException::withMessages(['stock_initial' => self::messageRefusStockInitial($e)]);
                }
            }

            // R-03 : le prix saisi ici est le prix ACTUEL de la fiche ; il ne
            // modifie jamais un coût de stock initial déjà figé.
            // L1 (M-05, A-28) : prix et seuil de sécurité journalisés.
            $avantParametrage = $article->only(['prix_unitaire', 'stock_securite', 'stock_initial']);
            $article->update([
                // Champ absent (requête directe) : prix conservé ; champ vidé : prix effacé (comportement existant).
                'prix_unitaire' => $request->has('prix_unitaire') ? $request->input('prix_unitaire') : $article->prix_unitaire,
                'stock_securite' => $request->filled('stock_securite') ? (int) $request->input('stock_securite') : (int) $article->stock_securite,
            ]);
            $article->refresh();
            app(\App\Parametrage\JournalReferentiels::class)->consignerModification($article, 'article', $avantParametrage, ['prix_unitaire', 'stock_securite', 'stock_initial']);

            \App\Stock\CoutStockInitial::figerAuParametrage($article, $ancienStockInitial);

            return redirect()
                ->route('articles.index')
                ->with('success', 'Stock paramétré avec succès.');
        }, 3);
    }

    /** H2c-6 : messages d'origine (H2b) des refus du stock initial levés par le registre. */
    private static function messageRefusStockInitial(RefusStockInitial $e): string
    {
        return match ($e->raison) {
            RefusStockInitial::NEGATIF => 'Le stock initial ne peut pas être négatif.',
            RefusStockInitial::NEGATIF_EXISTANT => 'Stock initial négatif existant : sa correction passe par la régularisation tracée (fiche article).',
            RefusStockInitial::MOUVEMENTS => self::MESSAGE_STOCK_INITIAL_MOUVEMENTS,
            RefusStockInitial::DIVERGENCE => sprintf(
                'Le stock disponible (%d) diffère déjà du stock initial (%d) : modification refusée, sans réalignement automatique. Corrigez l’écart par un inventaire (réalignement tracé).',
                $e->stockDisponible, $e->stockInitial
            ),
            default => throw $e,
        };
    }

    /**
     * M-04 (A-27) : archivage refusé si l'article est engagé (demande en
     * cours, commande ouverte, inventaire non validé) ; avertissement s'il
     * reste du stock. Journalisé.
     */
    public function destroy(\Illuminate\Http\Request $request, $id)
    {
        $article = Article::findOrFail($id);

        try {
            $avertissement = app(\App\Parametrage\ArchivageReferentiels::class)->archiverArticle($article, $request->input('motif_archivage'), auth()->user());
        } catch (\App\Parametrage\RefusArchivage $e) {
            return back()->with('error', $e->getMessage());
        }

        $reponse = redirect()->route('articles.index')->with('success', 'Article archivé avec succès');

        return $avertissement ? $reponse->with('warning', $avertissement) : $reponse;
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

            // H3 (D-02) : la date de mise au rebut n'est plus saisie ; le
            // serveur impose la date du jour (une date transmise est ignorée).

        ]);

        return DB::transaction(function () use ($request, $id) {
            // H2c-2 : écritures par RegistreStock (nouvelle instance à chaque
            // tentative : aucun verrou ni état conservé d'une tentative à l'autre).
            $registre = new RegistreStock();
            $article = $registre->verrouiller([(int) $id])->get((int) $id)
                ?? throw (new ModelNotFoundException())->setModel(Article::class, [$id]);
            $quantite = (int) $request->quantite;

            // H3 (D-02) : origine datée du jour par construction (date imposée
            // par le serveur, jamais celle de la requête).
            $origine = OrigineOperation::miseAuRebut($request->motif, auth()->id());

            // Contrôles d'origine, dans le même ordre : stock disponible (relu
            // sous verrou), puis chronologie (comptage, dernier mouvement).
            try {
                $registre->controlerDisponibilite([$article->id => $quantite]);
            } catch (StockInsuffisant) {
                return back()->with('error', 'Stock insuffisant');
            }

            try {
                $registre->controlerChronologie([$article->id], $origine);
            } catch (DateHorsChronologie $e) {
                return back()->with('error', $e->getMessage());
            }

            // Décrément conditionnel et mouvement REBUT (origine générique, sans
            // entité source), écrits ensemble par le registre. Un refus annule
            // toute la transaction, avec le message d'origine.
            try {
                $registre->rebuter($article->id, $quantite, $origine);
            } catch (StockInsuffisant) {
                throw new HttpResponseException(back()->with('error', 'Stock insuffisant'));
            } catch (DateHorsChronologie $e) {
                throw new HttpResponseException(back()->with('error', $e->getMessage()));
            }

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

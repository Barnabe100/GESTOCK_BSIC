<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\ResoutIdentifiantsPublics;
use App\Http\Requests\Inventaires\AjouterArticlesRequest;
use App\Http\Requests\Inventaires\CreerInventaireRequest;
use App\Http\Requests\Inventaires\EnteteInventaireRequest;
use App\Http\Requests\Inventaires\SaisieInventaireRequest;
use App\Inventaires\AnalyseInventaire;
use App\Inventaires\GestionInventaires;
use App\Inventaires\LectureStock;
use App\Inventaires\Perimetre;
use App\Inventaires\RefusInventaire;
use App\Models\Article;
use App\Models\Inventaire;
use App\Models\InventaireLigne;
use Illuminate\Http\Request;

/**
 * Module Inventaire : écrans et actions. Aucune écriture ni aucun calcul
 * métier ici : droits par InventairePolicy (chaque route), écritures par
 * GestionInventaires, calculs par AnalyseInventaire et LectureStock.
 */
class InventaireController extends Controller
{
    use ResoutIdentifiantsPublics;

    public function __construct(
        private GestionInventaires $gestion,
        private AnalyseInventaire $analyse,
        private LectureStock $stock,
    ) {
    }

    private function inventaire(string $id): Inventaire
    {
        return $this->trouverParIdentifiantPublic(Inventaire::class, $id);
    }

    /** Exécute une opération du service et convertit un refus métier en message. */
    private function executer(callable $operation, string|\Closure $succes, ?string $redirection = null)
    {
        try {
            $resultat = $operation();
        } catch (RefusInventaire $e) {
            return back()->withInput()->with('error', $e->getMessage())->with('details_refus', $e->details);
        }

        $reponse = $redirection ? redirect($redirection) : back();

        return $reponse->with('success', $succes instanceof \Closure ? $succes($resultat) : $succes);
    }

    public function index(Request $request)
    {
        $this->authorize('viewAny', Inventaire::class);
        $u = $request->user();

        $inventaires = Perimetre::visibles($u)->with('createur')->withCount([
            'lignes',
            'lignes as lignes_comptees_count' => fn ($q) => $q->where('statut_comptage', InventaireLigne::COMPTE),
        ])->orderByDesc('id')->get();

        $onglets = [
            'en_cours' => $inventaires->whereIn('statut', [Inventaire::BROUILLON, Inventaire::EN_COMPTAGE, Inventaire::REJETE]),
            'a_valider' => $inventaires->where('statut', Inventaire::A_VALIDER),
            'valides' => $inventaires->where('statut', Inventaire::VALIDE),
            'abandonnes' => $inventaires->where('statut', Inventaire::ABANDONNE),
        ];

        return view('inventaires.index', [
            'onglets' => $onglets,
            'estControleur' => Perimetre::estControleur($u),
            'estValidateur' => Perimetre::estValidateur($u),
        ]);
    }

    public function create()
    {
        $this->authorize('create', Inventaire::class);

        return view('inventaires.create', [
            'articles' => $this->articlesSelectionnables(),
        ]);
    }

    public function store(CreerInventaireRequest $request)
    {
        try {
            $inventaire = $this->gestion->creer($request->user(), $request->validated());
        } catch (RefusInventaire $e) {
            return back()->withInput()->with('error', $e->getMessage())->with('details_refus', $e->details);
        }

        return redirect()->route('inventaires.show', $inventaire)
            ->with('success', "Inventaire {$inventaire->reference} créé (brouillon).");
    }

    public function show(Request $request, string $id)
    {
        $inventaire = $this->inventaire($id);
        $this->authorize('view', $inventaire);
        if ($redirection = $this->versUrlCanonique($inventaire, $id)) {
            return $redirection;
        }

        $inventaire->load(['lignes.compteur', 'historique', 'createur', 'soumetteur', 'validateur']);
        $u = $request->user();
        $lignes = $inventaire->lignes;

        // Contrôles de cohérence actuels (informatifs) pendant le circuit.
        $controles = in_array($inventaire->statut, [Inventaire::EN_COMPTAGE, Inventaire::A_VALIDER, Inventaire::REJETE], true)
            ? $this->analyse->controler($lignes)
            : [];

        return view('inventaires.show', [
            'inventaire' => $inventaire,
            'lignes' => $lignes,
            'recap' => $this->analyse->recapitulatif($lignes),
            'controles' => $controles,
            'peutPiloter' => $u->can('piloter', $inventaire),
            'peutDecider' => $u->can('decider', $inventaire),
            'aParticipe' => Perimetre::aParticipe($u, $inventaire),
            'estValidateur' => Perimetre::estValidateur($u),
            'motifsManquants' => $this->analyse->messagesMotifsManquants($lignes),
            'intervenants' => Perimetre::intervenants($inventaire),
        ]);
    }

    public function edit(string $id)
    {
        $inventaire = $this->inventaire($id);
        $this->authorize('piloter', $inventaire);
        if (! $inventaire->enteteModifiable()) {
            return redirect()->route('inventaires.show', $inventaire)->with('error', 'L’en-tête ne peut plus être modifié à ce stade.');
        }

        return view('inventaires.edit', compact('inventaire'));
    }

    public function update(EnteteInventaireRequest $request, string $id)
    {
        $inventaire = $this->inventaire($id);
        $this->authorize('piloter', $inventaire);

        return $this->executer(fn () => $this->gestion->modifierEntete($inventaire, $request->user(), $request->validated()),
            'En-tête de l’inventaire modifié.', route('inventaires.show', $inventaire));
    }

    /** Sélection des articles d'un inventaire partiel. */
    public function selection(string $id)
    {
        $inventaire = $this->inventaire($id);
        $this->authorize('piloter', $inventaire);
        if (! $inventaire->selectionModifiable()) {
            return redirect()->route('inventaires.show', $inventaire)->with('error', 'La sélection d’articles ne peut plus être modifiée à ce stade.');
        }

        $inventaire->load('lignes');

        return view('inventaires.selection', [
            'inventaire' => $inventaire,
            'articles' => $this->articlesSelectionnables($inventaire),
        ]);
    }

    public function ajouterArticles(AjouterArticlesRequest $request, string $id)
    {
        $inventaire = $this->inventaire($id);
        $this->authorize('piloter', $inventaire);

        return $this->executer(fn () => $this->gestion->ajouterArticles($inventaire, $request->user(), $request->validated()['articles']),
            fn ($n) => "{$n} article(s) ajouté(s) à l’inventaire.");
    }

    public function retirerLigne(Request $request, string $id, int $ligne)
    {
        $inventaire = $this->inventaire($id);
        $this->authorize('piloter', $inventaire);

        return $this->executer(fn () => $this->gestion->retirerLigne($inventaire, $request->user(), $ligne), 'Article retiré de l’inventaire.');
    }

    public function demarrer(Request $request, string $id)
    {
        $inventaire = $this->inventaire($id);
        $this->authorize('piloter', $inventaire);

        return $this->executer(fn () => $this->gestion->demarrer($inventaire, $request->user()),
            'Comptage démarré : saisissez chaque quantité dès que l’article est compté.', route('inventaires.comptage', $inventaire));
    }

    /** Interface de comptage. */
    public function comptage(Request $request, string $id)
    {
        $inventaire = $this->inventaire($id);
        $this->authorize('piloter', $inventaire);
        if ($inventaire->statut !== Inventaire::EN_COMPTAGE) {
            return redirect()->route('inventaires.show', $inventaire)->with('error', 'La saisie n’est possible que pendant le comptage.');
        }

        $inventaire->load('lignes.compteur');
        $lignes = $inventaire->lignes;
        $articles = Article::whereIn('id', $lignes->pluck('article_id'))->get(['id', 'stock_disponible', 'stock_initial'])->keyBy('id');

        return view('inventaires.comptage', [
            'inventaire' => $inventaire,
            'lignes' => $lignes,
            'recap' => $this->analyse->recapitulatif($lignes),
            'registres' => $this->stock->registres($lignes->pluck('article_id')),
            'projections' => $articles->map(fn ($a) => (int) $a->stock_disponible),
            'controles' => $this->analyse->controler($lignes),
            'filtre' => $request->query('filtre', 'tous'),
        ]);
    }

    public function enregistrerComptage(SaisieInventaireRequest $request, string $id)
    {
        $inventaire = $this->inventaire($id);
        $this->authorize('piloter', $inventaire);

        return $this->executer(fn () => $this->gestion->saisir($inventaire, $request->user(), $request->saisies()),
            fn ($n) => "{$n} saisie(s) enregistrée(s).");
    }

    public function soumettre(Request $request, string $id)
    {
        $inventaire = $this->inventaire($id);
        $this->authorize('piloter', $inventaire);

        return $this->executer(fn () => $this->gestion->soumettre($inventaire, $request->user()),
            'Inventaire soumis pour validation.', route('inventaires.show', $inventaire));
    }

    public function reprendre(Request $request, string $id)
    {
        $inventaire = $this->inventaire($id);
        $this->authorize('piloter', $inventaire);

        return $this->executer(fn () => $this->gestion->reprendre($inventaire, $request->user()),
            'Comptage repris : corrigez les lignes concernées puis soumettez à nouveau.', route('inventaires.comptage', $inventaire));
    }

    public function abandonner(Request $request, string $id)
    {
        $inventaire = $this->inventaire($id);
        $this->authorize('piloter', $inventaire);

        return $this->executer(fn () => $this->gestion->abandonner($inventaire, $request->user(), $request->input('motif_abandon')),
            'Inventaire abandonné : ses articles sont libérés, aucun mouvement n’a été créé.', route('inventaires.show', $inventaire));
    }

    /** Interface de validation (récapitulatif, contrôles, décision). */
    public function validation(Request $request, string $id)
    {
        $inventaire = $this->inventaire($id);
        $this->authorize('view', $inventaire);
        if (! Perimetre::estValidateur($request->user()) || $inventaire->statut !== Inventaire::A_VALIDER) {
            abort(403);
        }

        $inventaire->load(['lignes.compteur', 'historique', 'createur', 'soumetteur']);
        $lignes = $inventaire->lignes;
        $controles = $this->analyse->controler($lignes);

        return view('inventaires.validation', [
            'inventaire' => $inventaire,
            'lignes' => $lignes,
            'recap' => $this->analyse->recapitulatif($lignes),
            'controles' => $controles,
            'bloquants' => array_merge(
                $this->analyse->messagesMotifsManquants($lignes),
                AnalyseInventaire::messagesBloquants($lignes->filter->estComptee(), $controles)
            ),
            'intervenants' => Perimetre::intervenants($inventaire),
            'peutDecider' => $request->user()->can('decider', $inventaire),
            'aParticipe' => Perimetre::aParticipe($request->user(), $inventaire),
            // D-01d : reliquats des commandes ouvertes, pour information à l'examen.
            'reliquats' => \App\Inventaires\EtatInventaire::reliquats($lignes->pluck('article_id')->map(fn ($id) => (int) $id)->all()),
        ]);
    }

    /** D-01d : état de l'inventaire au format PDF (mêmes droits que la fiche). */
    public function etatPdf(Request $request, string $id)
    {
        $inventaire = $this->inventaire($id);
        $this->authorize('view', $inventaire);

        $pdf = \Barryvdh\DomPDF\Facade\Pdf::loadView('inventaires.etat_pdf', ['donnees' => \App\Inventaires\EtatInventaire::donnees($inventaire)]);
        $canvas = $pdf->getDomPDF()->getCanvas();
        $canvas->page_text(25, 820, 'Généré le : '.now()->format('d-m-Y à H:i:s'), null, 9, [0, 0, 0]);
        $canvas->page_text(500, 820, 'Page {PAGE_NUM}/{PAGE_COUNT}', null, 9, [0, 0, 0]);

        return \App\Pdf\ReponsePdf::document($pdf, 'etat_inventaire_'.$inventaire->reference.'_'.now()->format('Ymd_His').'.pdf', $request);
    }

    /** D-01d : état de l'inventaire au format Excel (mêmes droits que la fiche). */
    public function etatExcel(string $id)
    {
        $inventaire = $this->inventaire($id);
        $this->authorize('view', $inventaire);

        return \Maatwebsite\Excel\Facades\Excel::download(
            new \App\Exports\EtatInventaireExport(\App\Inventaires\EtatInventaire::donnees($inventaire)),
            'etat_inventaire_'.$inventaire->reference.'.xlsx'
        );
    }

    public function valider(Request $request, string $id)
    {
        $inventaire = $this->inventaire($id);
        if ($inventaire->statut === Inventaire::VALIDE && Perimetre::estValidateur($request->user())) {
            // Double soumission : rien n'est refait.
            return redirect()->route('inventaires.show', $inventaire)->with('error', 'Cet inventaire est déjà validé : aucun nouvel ajustement n’a été créé.');
        }
        $this->authorize('decider', $inventaire);

        return $this->executer(fn () => $this->gestion->valider($inventaire, $request->user()),
            fn ($r) => sprintf('Inventaire validé : %d mouvement(s) d’ajustement, %d régularisation(s) de projection, %d ligne(s) non comptée(s) sans mouvement.',
                $r['mouvements'], $r['regularisations'], $r['non_comptees']),
            route('inventaires.show', $inventaire));
    }

    public function rejeter(Request $request, string $id)
    {
        $inventaire = $this->inventaire($id);
        $this->authorize('decider', $inventaire);

        return $this->executer(fn () => $this->gestion->rejeter($inventaire, $request->user(), $request->input('motif_rejet')),
            'Inventaire rejeté : il revient au contrôleur pour un nouveau comptage.', route('inventaires.show', $inventaire));
    }

    /**
     * Articles proposables : actifs, ou archivés avec stock ; marqués s'ils
     * sont déjà engagés dans un autre inventaire non validé.
     */
    private function articlesSelectionnables(?Inventaire $inventaire = null)
    {
        $articles = Article::with('categorie:id,libelle')->orderBy('libelle')
            ->get(['id', 'code', 'libelle', 'archiver', 'stock_disponible', 'stock_initial', 'categorie_id']);
        $registres = $this->stock->registres($articles->pluck('id'));
        $engages = InventaireLigne::whereNotNull('article_engage')->with('inventaire:id,reference')
            ->get(['inventaire_id', 'article_engage'])->keyBy('article_engage');
        $dejaPresents = $inventaire ? $inventaire->lignes->pluck('article_id')->flip() : collect();

        return $articles->filter(fn ($a) => ! $a->archiver || (int) $a->stock_disponible !== 0 || ($registres[$a->id] ?? 0) !== 0)
            ->reject(fn ($a) => isset($dejaPresents[$a->id]))
            ->map(fn ($a) => [
                'id' => $a->id,
                'code' => $a->code,
                'libelle' => $a->libelle,
                'categorie' => $a->categorie->libelle ?? '—',
                'archive' => (bool) $a->archiver,
                'stock_disponible' => (int) $a->stock_disponible,
                'registre' => $registres[$a->id] ?? 0,
                'engage_dans' => optional(optional($engages->get($a->id))->inventaire)->reference,
            ])->values();
    }
}

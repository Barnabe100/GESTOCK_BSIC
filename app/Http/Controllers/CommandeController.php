<?php

namespace App\Http\Controllers;

use Illuminate\Support\Facades\DB;
use App\Models\Commande;
use App\Models\Demande;
use App\Models\Fournisseur;
use Illuminate\Http\Request;
use App\Models\Article;
use App\Exports\CommandesExport;
use Maatwebsite\Excel\Facades\Excel;
use App\Models\ArticleCommande;
use App\Models\ReceptionCommande;
use App\Commandes\JournalCommandes;
use App\Commandes\LignesCommande;
use App\Formulaires\LignesSaisies;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use App\Demandes\JournalDemandes;
use App\Stock\RegistreStock;
use App\Stock\Registre\DateHorsChronologie;
use App\Stock\Registre\OrigineOperation;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\Exceptions\HttpResponseException;

class CommandeController extends Controller
{
    use Concerns\ResoutIdentifiantsPublics;

    /** E2 : guide l'utilisateur après la création (l'ajout des articles se fait dans le détail). */
    public const MESSAGE_APRES_CREATION = 'Pour ajouter les articles à votre commande, accédez à son détail en cliquant sur le bouton Détail.';

    /** H3 (A-17) : date de commande valide, au format AAAA-MM-JJ, jamais future (contrôle serveur). */
    public const REGLE_DATE_COMMANDE = 'required|date_format:Y-m-d|before_or_equal:today';

    public const MESSAGES_DATE_COMMANDE = [
        'date.required' => 'La date de la commande est obligatoire.',
        'date.date_format' => 'La date de la commande est invalide.',
        'date.before_or_equal' => 'La date de la commande ne peut pas être postérieure à aujourd’hui.',
    ];

    /** Q2 : message commun des gardes de modification (en-tête et lignes). */
    public const MESSAGE_NON_MODIFIABLE = 'Cette commande n’est modifiable qu’« En préparation » (après un rejet, elle y revient pour correction).';



    // public function __construct()
    // {
    //     $this->middleware('permission:lister-commande')->only(['index', 'show']);

    //     $this->middleware('permission:creer-commande')->only([
    //         'create',
    //         'store',
    //         'soumettre',
    //     ]);

    //     $this->middleware('permission:modifier-commande')->only([
    //         'edit',
    //         'update',
    //     ]);

    //     $this->middleware('permission:supprimer-commande')->only([
    //         'destroy',
    //     ]);

    //     $this->middleware('permission:valider-commande')->only([
    //         'valider',
    //     ]);

    //     $this->middleware('permission:livrer-commande')->only([
    //         'livrer',
    //     ]);
    // }

    /**
     * Socle des droits : la route du module exige « acceder-commandes » ;
     * la préparation (création, modification) est réservée aux rôles de
     * l'interface (Gestionnaire, SuperAdmin) et l'archivage au SuperAdmin.
     */
    public function __construct()
    {
        $this->middleware('can:preparer-commandes')->only(['create', 'store', 'edit', 'update']);
        $this->middleware('can:supprimer-commandes')->only(['destroy']);
    }

    /**
     * Accès complet au module (rôles du module) ; à défaut, consultation des
     * seules commandes réceptionnées (livraison = 1 : toutes les quantités
     * reçues, libellé « Receptionnée » des vues).
     */
    private function accesComplet(): bool
    {
        return \App\Autorisation\Capacites::autorise(auth()->user(), 'acceder-commandes');
    }

    public function index()
    {

        // $commandes = Commande::with('fournisseur')
        //     ->where('archiver', 0)
        //     ->get();

        $commandes = Commande::with([
            'fournisseur',
            'articles.article'
        ])
            ->where('archiver', 0)
            // A1 : sans l'accès complet au module, seules les commandes
            // réceptionnées (entièrement reçues) sont consultables.
            // C1 : le Validateur commande ne voit jamais une commande « En
            // préparation » (filtre serveur commun : liste, détail, exports).
            ->visiblesPour(auth()->user())
            // Lot C : dernier événement du journal (badge « Rejetée »), sans requête par ligne.
            ->addSelect(['derniere_action_journal' => \App\Models\HistoriqueCommande::select('action')
                ->whereColumn('commande_id', 'commandes.id')->orderByDesc('id')->limit(1)])
            ->latest()
            ->get();

        // Lot E4 : onglets de suivi (Gestionnaire, Validateur commande,
        // SuperAdmin), calculés côté serveur à partir de la dernière décision
        // du Validateur commande ; le Consultant garde la liste unique.
        $user = auth()->user();
        $avecOnglets = \App\Autorisation\Capacites::autorise($user, 'acceder-commandes');
        $preparateur = \App\Autorisation\Capacites::autorise($user, 'preparer-commandes');
        $onglets = [];
        $rejeteesResume = collect();

        if ($avecOnglets) {
            $parOnglet = $commandes->groupBy(fn (Commande $c) => $c->ongletSuivi());
            foreach ([Commande::ONGLET_A_TRAITER, Commande::ONGLET_VALIDEES, Commande::ONGLET_CLOTUREES, Commande::ONGLET_REJETEES, Commande::ONGLET_PREPARATION] as $cle) {
                $onglets[$cle] = $parOnglet->get($cle, collect())->values();
            }

            // C1 : le Validateur commande n'accède jamais au contenu d'une commande
            // en préparation. Son onglet « Rejetées » présente donc un résumé de
            // la décision (référence, fournisseur, motif, auteur, date), sans
            // lien vers le détail ni les lignes.
            if (! $preparateur) {
                $rejeteesResume = Commande::with('fournisseur')
                    ->where('archiver', 0)
                    ->rejeteeActuellement()
                    ->latest()
                    ->get();
                $rejets = \App\Models\HistoriqueCommande::whereIn('commande_id', $rejeteesResume->pluck('id'))
                    ->where('action', JournalCommandes::REJET)
                    ->orderBy('id')
                    ->get()
                    ->keyBy('commande_id');
                $rejeteesResume->each(fn (Commande $c) => $c->setRelation('dernierRejet', $rejets->get($c->id)));
            }
        }

        return view('commandes.index', compact('commandes', 'avecOnglets', 'preparateur', 'onglets', 'rejeteesResume'));
    }

    public function create()
    {
        $fournisseurs = Fournisseur::where('archiver', 0)->orderBy('nom')->get();
        // Refonte : lignes saisies sur la page de création (même liste
        // d'articles que le détail de la commande, prix de l'article proposé).
        $articles = $this->articlesProposes();

        return view('commandes.create', compact('fournisseurs', 'articles'));
    }

    /** Refonte : messages des contrôles de l'en-tête d'une commande (en français). */
    public const MESSAGES_COMMANDE = [
        'numero_bon_commande.required' => 'Le numéro du bon de commande est obligatoire.',
        'numero_bon_commande.max' => 'Le numéro du bon de commande ne peut pas dépasser 255 caractères.',
        'numero_bon_commande.unique' => self::MESSAGE_NUMERO_BON_UTILISE,
        'num_facture_proforma.required' => 'Le numéro de la facture proforma est obligatoire.',
        'num_facture_proforma.max' => 'Le numéro de la facture proforma ne peut pas dépasser 255 caractères.',
        'libelle.required' => 'Le libellé de la commande est obligatoire.',
        'libelle.max' => 'Le libellé de la commande ne peut pas dépasser 255 caractères.',
        'montant.required' => 'Le montant global de la commande est obligatoire.',
        'montant.numeric' => 'Le montant global de la commande doit être un nombre.',
        'montant.min' => 'Le montant global de la commande ne peut pas être négatif.',
        'montant.max' => 'Le montant global de la commande saisi est trop élevé.',
        'fournisseur_id.required' => 'Veuillez sélectionner un fournisseur.',
        'fournisseur_id.exists' => 'Le fournisseur sélectionné est introuvable.',
    ] + self::MESSAGES_DATE_COMMANDE;

    public const MESSAGE_NUMERO_BON_UTILISE = 'Ce numéro de bon de commande est déjà utilisé par une autre commande.';

    public const MESSAGE_ENREGISTREE_EN_PREPARATION = 'La commande est enregistrée « En préparation ». Pour la soumettre à validation, le montant global doit être entièrement réparti entre les lignes.';

    /**
     * Articles proposés dans les lignes. Arbitrage métier : tous les articles
     * actifs (non archivés), avec ou sans prix enregistré (le prix se saisit
     * alors dans la ligne), plus ceux déjà présents dans la commande.
     */
    private function articlesProposes(array $dejaPresents = [])
    {
        return Article::where('archiver', 0)
            ->orWhereIn('id', $dejaPresents ?: [0])
            ->orderBy('libelle')
            ->get(['id', 'libelle', 'prix_unitaire']);
    }

    /**
     * Refonte : validation de l'en-tête et, le cas échéant, des lignes, en une
     * fois. Règles d'en-tête existantes conservées ; seuls des contrôles de
     * format sont ajoutés (montant numérique, longueurs des colonnes, n° de
     * bon unique sans erreur technique en modification).
     *
     * @return array{0: array, 1: array}
     */
    private function validerSaisie(Request $request, ?Commande $commande, bool $avecLignes, array $articlesDejaPresents = []): array
    {
        $unique = Rule::unique('commandes', 'numero_bon_commande');

        $regles = $commande === null
            ? [
                // Création. Arbitrage métier : libellé, facture proforma et
                // montant global obligatoires, comme en modification et comme
                // à l'écran. Le montant global reste l'enveloppe plafond
                // saisie, jamais calculée à partir des lignes.
                'numero_bon_commande' => ['required', 'max:255', $unique],
                'num_facture_proforma' => ['required', 'max:255'],
                'date' => self::REGLE_DATE_COMMANDE,
                'libelle' => ['required', 'max:255'],
                'montant' => ['required', 'numeric', 'min:0', 'max:'.LignesSaisies::MONTANT_MAX],
                'fournisseur_id' => ['required', 'exists:fournisseurs,id'],
            ]
            : [
                // Modification : mêmes champs obligatoires qu'avant ; n° de bon
                // unique hors la commande elle-même (message clair, plus
                // d'erreur technique sur un doublon).
                'numero_bon_commande' => ['required', 'max:255', $unique->ignore($commande->id)],
                'num_facture_proforma' => ['required', 'max:255'],
                'date' => self::REGLE_DATE_COMMANDE,
                'libelle' => ['required', 'max:255'],
                'montant' => ['required', 'numeric', 'min:0', 'max:'.LignesSaisies::MONTANT_MAX],
                'fournisseur_id' => ['required', 'exists:fournisseurs,id'],
            ];

        $messages = self::MESSAGES_COMMANDE;
        $donnees = $request->only(['numero_bon_commande', 'num_facture_proforma', 'date', 'libelle', 'montant', 'fournisseur_id']);
        $lignes = [];

        if ($avecLignes) {
            $lignes = LignesSaisies::depuis($request, ['article_id', 'quantite', 'prix_unitaire']);
            $donnees['lignes'] = $lignes ?? LignesCommande::MESSAGE_LIGNES_INVALIDES;
            $regles += LignesCommande::regles();
            $messages += LignesCommande::messages();
        }

        $validateur = Validator::make($donnees, $regles, $messages);

        if ($avecLignes) {
            app(LignesCommande::class)->controler($validateur, $lignes ?? [], $articlesDejaPresents);
        }

        return [$validateur->validate(), $lignes ?? []];
    }

    /** Doublon du n° de bon détecté par la base (saisies simultanées) : message clair. */
    private static function siNumeroBonEnDouble(\Closure $operation)
    {
        try {
            return $operation();
        } catch (UniqueConstraintViolationException $e) {
            throw ValidationException::withMessages(['numero_bon_commande' => self::MESSAGE_NUMERO_BON_UTILISE]);
        }
    }

    public function store(Request $request)
    {
        // Refonte : en-tête et lignes contrôlés ensemble ; le montant global
        // reste l'enveloppe plafond saisie (jamais calculée depuis les lignes).
        [$valide, $lignes] = $this->validerSaisie($request, null, true);

        // En-tête et lignes dans une seule transaction (tout ou rien), statut
        // « En préparation », aucun mouvement de stock.
        $commande = self::siNumeroBonEnDouble(fn () => DB::transaction(function () use ($valide, $lignes) {
            $commande = Commande::create([
                'numero_bon_commande' => $valide['numero_bon_commande'],
                'num_facture_proforma' => $valide['num_facture_proforma'],
                'date' => $valide['date'],
                'libelle' => $valide['libelle'],
                'montant' => $valide['montant'],
                'fournisseur_id' => $valide['fournisseur_id'],
                'validation' => 0,
                'livraison' => 0,
                'statut' => 'En préparation',
                'archiver' => 0
            ]);

            app(LignesCommande::class)->creer($commande, $lignes);

            return $commande;
        }));

        if ($lignes === []) {
            // E2 : message d'accompagnement, posé uniquement après une création
            // sans ligne (même mécanisme d'affichage que pour les demandes : A1).
            return redirect()->route('commandes.index')
                ->with('success', 'Commande créée')
                ->with('accompagnement', self::MESSAGE_APRES_CREATION);
        }

        return redirect()->route('commandes.show', $commande)
            ->with('success', 'Commande créée avec '.count($lignes).' ligne'.(count($lignes) > 1 ? 's' : '').'.')
            ->with('info', self::MESSAGE_ENREGISTREE_EN_PREPARATION);
    }

    public function show($id)
    {
        //$commande = Commande::with('fournisseur')->findOrFail($id);
        $commande = $this->trouverParIdentifiantPublic(Commande::class, $id, fn ($q) => $q->with([
            'fournisseur',
            'articles.article'
        ]));

        // A1 : accès direct à une commande non réceptionnée refusé au Consultant.
        // C1 : accès direct à une commande « En préparation » refusé au
        // Validateur commande (même filtre que la liste).
        abort_unless($commande->estVisiblePar(auth()->user()), 403);

        // D14 : ancienne URL numérique, une fois l'accès vérifié -> URL ULID (302).
        if ($redirection = $this->versUrlCanonique($commande, $id)) {
            return $redirection;
        }

        // Arbitrage métier : articles actifs, avec ou sans prix enregistré (le
        // prix unitaire se saisit alors dans la ligne) ; jamais un article archivé.
        $articles = Article::where('archiver', 0)
            ->orderBy('libelle')
            ->get();
        // Lot C : journal des décisions et motif du rejet en cours.
        $commande->load('historique');
        $rejetActif = app(JournalCommandes::class)->motifActif($commande);

        return view('commandes.show', compact('commande', 'articles', 'rejetActif'));
    }

    // 🔥 EDIT
    public function edit($id)
    {
        $commande = $this->trouverParIdentifiantPublic(Commande::class, $id);

        // D14 : ancienne URL numérique -> URL ULID (302), après les contrôles
        // d'accès existants (middleware de la route).
        if ($redirection = $this->versUrlCanonique($commande, $id)) {
            return $redirection;
        }

        // Q2 : modification seulement « En préparation » (y compris après un rejet).
        if (! $commande->estModifiable()) {
            return redirect()->route('commandes.show', $commande)->with('error', self::MESSAGE_NON_MODIFIABLE);
        }

        // Fournisseur actuel toujours proposé, même archivé depuis.
        $fournisseurs = Fournisseur::where('archiver', 0)
            ->orWhere('id', $commande->fournisseur_id)
            ->orderBy('nom')
            ->get();

        // Refonte : lignes modifiables sur la même page (mêmes conditions que
        // l'ajout ligne par ligne : « En préparation », avant validation).
        $commande->load('articles');
        $articles = $this->articlesProposes($commande->articles->pluck('article_id')->map(fn ($id) => (int) $id)->all());
        $lignesInitiales = $commande->articles->values()->map(fn ($l) => [
            'article_id' => (int) $l->article_id,
            'quantite' => (int) $l->quantite,
            'prix_unitaire' => $l->prix_unitaire,
        ])->all();

        return view('commandes.edit', compact('commande', 'fournisseurs', 'articles', 'lignesInitiales'));
    }

    // 🔥 UPDATE
    public function update(Request $request, $id)
    {
        $commande = $this->trouverParIdentifiantPublic(Commande::class, $id);

        // 🔥 bloquer si déjà validée
        if ($commande->validation) {
            return back()->with('error', 'Commande déjà validée');
        }

        // Q2 : plus aucune modification pendant « Prête pour validation ».
        if (! $commande->estModifiable()) {
            return back()->with('error', self::MESSAGE_NON_MODIFIABLE);
        }

        // Refonte : lignes traitées seulement si le formulaire les transmet
        // (marqueur avec_lignes) ; sinon seul l'en-tête change, comme avant.
        $avecLignes = $request->has(LignesSaisies::MARQUEUR);
        $dejaPresents = $avecLignes
            ? ArticleCommande::where('commande_id', $commande->id)->pluck('article_id')->map(fn ($id) => (int) $id)->all()
            : [];
        [$valide, $lignes] = $this->validerSaisie($request, $commande, $avecLignes, $dejaPresents);

        // En-tête et lignes dans une seule transaction, commande verrouillée ;
        // conditions de modification revérifiées sous verrou.
        return self::siNumeroBonEnDouble(fn () => DB::transaction(function () use ($commande, $valide, $avecLignes, $lignes) {
            $commande = Commande::whereKey($commande->id)->lockForUpdate()->firstOrFail();

            if ($commande->validation) {
                return back()->withInput()->with('error', 'Commande déjà validée');
            }

            if (! $commande->estModifiable()) {
                return back()->withInput()->with('error', self::MESSAGE_NON_MODIFIABLE);
            }

            $commande->update([
                'numero_bon_commande' => $valide['numero_bon_commande'],
                'num_facture_proforma' => $valide['num_facture_proforma'],
                'date' => $valide['date'],
                'libelle' => $valide['libelle'],
                'montant' => $valide['montant'],
                'fournisseur_id' => $valide['fournisseur_id'],
            ]);

            if ($avecLignes && ($refus = app(LignesCommande::class)->synchroniser($commande, $lignes)) !== null) {
                // Annule toute la transaction (en-tête compris).
                throw ValidationException::withMessages(['lignes' => $refus]);
            }

            // Lot 3 (D13) : plus d'identifiant numérique ajouté à l'URL de la liste.
            return redirect()->route('commandes.index')
                ->with('success', 'Commande modifiée');
        }));
    }

    // 🔥 SUPPRESSION LOGIQUE
    /**
     * Archivage (aucune suppression physique), réservé à supprimer-commandes
     * (SuperAdmin), jamais pour une commande validée. M-03 : motif obligatoire,
     * journalisé.
     */
    public function destroy(Request $request, $id)
    {
        $commande = $this->trouverParIdentifiantPublic(Commande::class, $id);

        if ($commande->validation) {
            return back()->with('error', 'Impossible de supprimer une commande validée');
        }

        [$motif, $erreur] = JournalDemandes::validerMotif($request->input('motif_archivage'), 'Le motif de l’archivage');
        if ($erreur) {
            return back()->with('error', $erreur);
        }

        return DB::transaction(function () use ($commande, $motif) {
            $commande = Commande::whereKey($commande->id)->lockForUpdate()->firstOrFail();
            if ($commande->validation) {
                return back()->with('error', 'Impossible de supprimer une commande validée');
            }

            $commande->update(['archiver' => 1]);
            app(JournalCommandes::class)->consigner($commande, JournalCommandes::ARCHIVAGE, $commande->statut, $motif);

            return redirect()->route('commandes.index')->with('success', 'Commande archivée');
        });
    }

    public const MESSAGE_RECEPTION_COMMANDE_CLOSE = 'Cette commande est close (soldée ou annulée) : aucune réception n’est possible.';

    /**
     * Lot I (E-02, A-18) : solde d'une commande validée partiellement reçue.
     * Le reliquat est abandonné (conservé pour information dans le journal) ;
     * aucun mouvement de stock, aucune modification des quantités reçues.
     */
    public function solder(Request $request, $id)
    {
        return $this->cloturer($request, $id, JournalCommandes::SOLDE);
    }

    /** Lot I (E-02, A-18) : annulation d'une commande validée dont rien n'a été reçu. */
    public function annuler(Request $request, $id)
    {
        return $this->cloturer($request, $id, JournalCommandes::ANNULATION);
    }

    private function cloturer(Request $request, $id, string $action)
    {
        [$motif, $erreur] = JournalDemandes::validerMotif(
            $request->input('motif_cloture'),
            $action === JournalCommandes::SOLDE ? 'Le motif du solde' : 'Le motif de l’annulation'
        );
        if ($erreur) {
            return back()->with('error', $erreur);
        }

        return DB::transaction(function () use ($id, $action, $motif) {
            $commande = $this->trouverParIdentifiantPublicVerrouille(Commande::class, $id);
            abort_unless($commande->estVisiblePar(auth()->user()), 403);

            if (! $commande->validation || $commande->archiver) {
                return back()->with('error', 'Seule une commande validée peut être soldée ou annulée.');
            }
            if ($commande->estCloturee()) {
                return back()->with('error', 'Cette commande est déjà close.');
            }
            if ($commande->livraison) {
                return back()->with('error', 'Cette commande est entièrement réceptionnée : rien à solder ni à annuler.');
            }

            $lignes = ArticleCommande::with('article')->where('commande_id', $commande->id)->lockForUpdate()->orderBy('id')->get();
            $recu = (int) $lignes->sum('quantite_livree');

            if ($action === JournalCommandes::SOLDE && $recu === 0) {
                return back()->with('error', 'Aucune quantité n’a été reçue : annulez la commande au lieu de la solder.');
            }
            if ($action === JournalCommandes::ANNULATION && $recu > 0) {
                return back()->with('error', 'Une partie de la commande a déjà été reçue : soldez la commande au lieu de l’annuler.');
            }

            $statutAvant = $commande->statut;
            $commande->update(['statut' => $action === JournalCommandes::SOLDE ? Commande::STATUT_SOLDEE : Commande::STATUT_ANNULEE]);

            app(JournalCommandes::class)->consigner($commande, $action, $statutAvant, $motif, [
                'lignes' => $lignes->map(fn ($l) => [
                    'article_id' => (int) $l->article_id,
                    'article' => optional($l->article)->libelle,
                    'commandee' => (int) $l->quantite,
                    'recue' => (int) $l->quantite_livree,
                    'reliquat' => (int) $l->quantite_restante,
                ])->values()->all(),
            ]);

            return redirect()->route('commandes.show', $commande)->with('success',
                $action === JournalCommandes::SOLDE ? 'Commande soldée : le reliquat ne sera plus réceptionné.' : 'Commande annulée.');
        });
    }

    // 🔥 VALIDATION
    public function valider($id)
    {
        return DB::transaction(function () use ($id) {
            $commande = $this->trouverParIdentifiantPublicVerrouille(Commande::class, $id);

            if ($commande->validation) {
                return back()->with('error', 'Déjà validée');
            }

            // Validation d'une commande soumise uniquement (statut « Prête pour
            // validation »).
            abort_unless($commande->statut === 'Prête pour validation', 403);

            // Décision 3.6 : la soumission et la validation d'une même commande
            // sont faites par deux personnes différentes.
            if ((int) $commande->soumise_par === (int) auth()->id()) {
                abort(403);
            }

            $statutAvant = $commande->statut;

            $commande->update([
                'validation' => 1,
                'validee_par' => auth()->id(),
                'validee_le' => now(),
            ]);

            // Lot C : la validation est tracée dans le journal (même transaction).
            app(JournalCommandes::class)->consigner($commande, JournalCommandes::VALIDATION, $statutAvant);

            return back()->with('success', 'Commande validée');
        });
    }

    /**
     * C2 : rejet par le Validateur commande d'une commande soumise. Motif
     * obligatoire (contrôlé côté serveur), jamais par la personne qui l'a
     * soumise (décision 3.6), commande verrouillée, transaction. La commande
     * retourne « En préparation » au Gestionnaire pour correction : ses lignes
     * sont conservées telles quelles (aucune écriture sur les lignes) ; le
     * motif, l'auteur et la date sont consignés dans le journal.
     */
    public function rejeter(Request $request, $id)
    {
        return DB::transaction(function () use ($request, $id) {
            $commande = $this->trouverParIdentifiantPublicVerrouille(Commande::class, $id);

            abort_unless(
                $commande->statut === Commande::STATUT_PRETE && ! $commande->validation && ! $commande->livraison,
                403
            );

            if ((int) $commande->soumise_par === (int) auth()->id()) {
                abort(403);
            }

            [$motif, $erreur] = JournalDemandes::validerMotif($request->input('motif_rejet'));
            if ($erreur) {
                return back()->with('error', $erreur);
            }

            $statutAvant = $commande->statut;

            $commande->update(['statut' => Commande::STATUT_PREPARATION]);

            app(JournalCommandes::class)->consigner($commande, JournalCommandes::REJET, $statutAvant, $motif);

            // Le validateur ne voit plus la commande (C1) : retour à la liste.
            return redirect()->route('commandes.index')->with('success', 'Commande rejetée : elle retourne au gestionnaire pour correction.');
        });
    }

    /**
     * Réception (totale ou partielle) d'une commande validée.
     *
     * Atomique : tout est contrôlé AVANT la moindre écriture (commande
     * validée, date, quantités entières positives ou nulles, au moins une
     * quantité reçue, aucune quantité au-delà du reste à livrer), puis tout est
     * écrit dans une seule transaction, sous verrou de la commande, de ses
     * lignes et des articles. Le jeton du formulaire est enregistré avec une
     * contrainte d'unicité : une réception rejouée n'est jamais comptée ni
     * mouvementée deux fois.
     */
    public function livrer(
        Request $request,
        $id
    ) {
        $request->validate([
            // H3 (D-02) : date valide, jamais future ; plancher, date de commande
            // et comptage contrôlés sous verrou par RegistreStock.
            'date_livraison' => 'required|date_format:Y-m-d|before_or_equal:today',
            'quantites' => 'nullable|array',
            'quantites.*' => 'nullable|integer|min:0',
            'jeton_reception' => 'required|string|max:64',
        ], [
            'date_livraison.required' => 'La date de réception est obligatoire.',
            'date_livraison.date_format' => 'La date de réception est invalide.',
            'date_livraison.before_or_equal' => 'La date de réception ne peut pas être postérieure à aujourd’hui.',
            'quantites.*.integer' => 'Les quantités reçues doivent être des nombres entiers.',
            'quantites.*.min' => 'Les quantités reçues ne peuvent pas être négatives.',
        ]);

        $jeton = (string) $request->input('jeton_reception');

        return DB::transaction(function () use ($request, $id, $jeton) {
            $commande = $this->trouverParIdentifiantPublicVerrouille(Commande::class, $id);

            if (! $commande->validation) {
                return back()->with('error', 'Validez d’abord la commande');
            }

            // Lot I (E-02) : une commande soldée ou annulée n'accepte plus aucune réception.
            if ($commande->estCloturee()) {
                return back()->with('error', self::MESSAGE_RECEPTION_COMMANDE_CLOSE);
            }

            if (ReceptionCommande::where('jeton', $jeton)->exists()) {
                return back()->with('error', 'Cette réception a déjà été enregistrée.');
            }

            $lignes = ArticleCommande::with('article')
                ->where('commande_id', $commande->id)
                ->orderBy('id')
                ->lockForUpdate()
                ->get();

            $quantites = (array) $request->input('quantites', []);
            $aRecevoir = [];

            // 1. Contrôles complets, sans aucune écriture.
            foreach ($quantites as $ligneId => $valeur) {
                if (! $lignes->contains('id', (int) $ligneId)) {
                    abort(403);
                }
            }

            foreach ($lignes as $ligne) {
                $quantiteRecue = (int) ($quantites[$ligne->id] ?? 0);

                if ($quantiteRecue <= 0) {
                    continue;
                }

                if ($quantiteRecue > $ligne->quantite_restante) {
                    return back()->with(
                        'error',
                        'Quantité reçue supérieure à la quantité restante pour '.$ligne->article->libelle
                    );
                }

                $aRecevoir[] = [$ligne, $quantiteRecue];
            }

            if ($aRecevoir === []) {
                return back()->with('error', 'Aucune quantité reçue n’a été saisie.');
            }

            $dateReception = $request->date_livraison;

            // Module Inventaire : articles verrouillés par identifiant croissant
            // (même ordre que la livraison et la validation d'inventaire), puis
            // refus d'une date antérieure au comptage d'inventaire d'un article.
            // H2c-3 : verrous pris par RegistreStock (nouvelle instance à chaque
            // tentative : aucun verrou ni état conservé d'une tentative à l'autre).
            $registre = new RegistreStock();
            $articlesRecus = $registre->verrouiller(array_map(fn ($r) => $r[0]->article_id, $aRecevoir));

            // H3 (D-02) : chronologie de tous les articles reçus, sous verrou,
            // avant toute écriture (jamais future, ni avant la commande, le
            // comptage, le dernier mouvement ou la création de l'article). Le
            // même contrôle est refait, définitivement, à chaque écriture.
            try {
                $registre->controlerChronologie($articlesRecus->keys(), OrigineOperation::commande($commande, null, $dateReception, auth()->id()));
            } catch (DateHorsChronologie $e) {
                return back()->with('error', $e->getMessage());
            }

            ReceptionCommande::create([
                'commande_id' => $commande->id,
                'jeton' => $jeton,
                'date_reception' => $dateReception,
                'quantite_totale' => array_sum(array_column($aRecevoir, 1)),
                'user_id' => auth()->id(),
            ]);

            // 2. Écritures (règles de stock existantes inchangées).
            foreach ($aRecevoir as [$ligne, $quantiteRecue]) {
                // Article absent : 404, comme l'ancien firstOrFail() (toute la transaction est annulée).
                $article = $articlesRecus->get($ligne->article_id)
                    ?? throw (new ModelNotFoundException())->setModel(Article::class, [$ligne->article_id]);

                $ligne->update([
                    'quantite_livree' => $ligne->quantite_livree + $quantiteRecue,
                    'quantite_restante' => $ligne->quantite_restante - $quantiteRecue,
                ]);

                // P1-04 : la réception ne modifie plus stock_initial. Les états
                // calculent « stock_initial + entrées − sorties » : augmenter
                // stock_initial ET créer le mouvement ENTREE comptait deux fois
                // la première réception. La quantité reçue est prise en compte
                // une seule fois, par le mouvement ENTREE ci-dessous.

                // H2c-3 : stock disponible +q et mouvement ENTREE (prix de la
                // ligne, origine COMMANDE, motif « Réception commande N° … »,
                // date de réception, auteur) écrits ensemble par le registre.
                try {
                    $registre->entrer($article->id, $quantiteRecue, OrigineOperation::commande(
                        $commande,
                        $ligne->prix_unitaire === null ? null : (float) $ligne->prix_unitaire,
                        $dateReception,
                        auth()->id()
                    ));
                } catch (DateHorsChronologie $e) {
                    // Annule toute la transaction, puis affiche le message.
                    throw new HttpResponseException(back()->with('error', $e->getMessage()));
                }
            }

            // Commande totalement reçue ?
            if (ArticleCommande::where('commande_id', $commande->id)->sum('quantite_restante') == 0) {
                $commande->update([
                    'livraison' => 1,
                    'date_livraison' => $dateReception,
                ]);
            }

            return back()->with('success', 'Réception enregistrée');
        }, 3); // H2c-3 (DC-2) : 3 tentatives en cas d'interblocage, comme les autres opérations de stock.
    }

    /**
     * Soumission (C3 : et nouvelle soumission après un rejet). Transaction et
     * verrou de la commande ; les lignes ne sont ni recréées ni copiées : la
     * commande corrigée est soumise telle quelle. Événement consigné au journal.
     */
    public function soumettre($id)
    {
        return DB::transaction(function () use ($id) {
            $commande = $this->trouverParIdentifiantPublicVerrouille(Commande::class, $id);
            $commande->load('articles');

            // La commande doit être en préparation
            if ($commande->statut != Commande::STATUT_PREPARATION || $commande->validation) {
                return back()->with(
                    'error',
                    'Cette commande ne peut plus être soumise.'
                );
            }

            // Au moins un article
            if ($commande->articles->isEmpty()) {
                return back()->with(
                    'error',
                    'Veuillez ajouter au moins un article.'
                );
            }

            // Vérification du montant utilisé
            $montantUtilise = $commande->articles->sum(function ($item) {
                return $item->quantite * $item->prix_unitaire;
            });

            if ($montantUtilise != $commande->montant) {
                return back()->with(
                    'error',
                    'Le montant de la commande doit être entièrement réparti avant la soumission.'
                );
            }

            $journal = app(JournalCommandes::class);
            $nouvelle = $journal->aDejaEteRejetee($commande);
            $statutAvant = $commande->statut;

            $commande->update([
                'statut' => Commande::STATUT_PRETE,
                'soumise_par' => auth()->id(),
                'soumise_le' => now(),
            ]);

            $journal->consigner($commande, $nouvelle ? JournalCommandes::NOUVELLE_SOUMISSION : JournalCommandes::SOUMISSION, $statutAvant);

            return redirect()
                ->route('commandes.index')
                ->with(
                    'success',
                    $nouvelle ? 'Commande corrigée et soumise à nouveau.' : 'Commande soumise avec succès.'
                );
        });
    }


    //Export Excel
    public function exportExcel()
    {
        // Arbitrage A : sans l'accès complet au module, export limité aux
        // commandes entièrement réceptionnées (filtre côté serveur).
        return Excel::download(
            new CommandesExport(utilisateur: auth()->user()),
            'commandes.xlsx'
        );
    }

    //Export CSV
    public function exportCsv()
    {
        // Arbitrage A : sans l'accès complet au module, export limité aux
        // commandes entièrement réceptionnées (filtre côté serveur).
        return Excel::download(
            new CommandesExport(utilisateur: auth()->user()),
            'commandes.csv'
        );
    }
}

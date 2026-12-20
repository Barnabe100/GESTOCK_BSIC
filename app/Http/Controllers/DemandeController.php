<?php

namespace App\Http\Controllers;

use App\Support\ListesPaginees;

use App\Demandes\JournalDemandes;
use App\Demandes\LignesDemande;
use App\Formulaires\LignesSaisies;
use Illuminate\Support\Facades\Validator;

use App\Models\Demande;
use App\Models\Article;
use Illuminate\Http\Request;
use App\Exports\DemandesExport;
use Maatwebsite\Excel\Facades\Excel;
use App\Models\ArticleDemande;
use App\Models\User;
use App\Services\DesignationSuperieur;
use App\Services\GestionInterims;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Http\Exceptions\HttpResponseException;
use App\Stock\RegistreStock;
use App\Stock\Registre\OrigineOperation;
use App\Stock\Registre\StockInsuffisant;
use App\Stock\Registre\DateHorsChronologie;
use Carbon\Carbon;
use HasRoles;

class DemandeController extends Controller
{
    /** A1 : guide le demandeur après la création (l'ajout des articles est une étape distincte). */
    public const MESSAGE_APRES_CREATION = 'Votre demande a été créée. Pour ajouter des articles, veuillez accéder au détail de la demande.';

    /** H2c-4 : livraison refusée si un article de la demande est introuvable (aucune écriture). */
    public const MESSAGE_ARTICLE_INTROUVABLE = 'Un article de cette demande est introuvable (article n° %d) : la livraison est annulée et aucune sortie de stock n’a été enregistrée.';

    use Concerns\ResoutIdentifiantsPublics;

    /** D6 : service unique d'écriture du journal des décisions. */
    private function journal(): JournalDemandes
    {
        return app(JournalDemandes::class);
    }


    public function index(Request $request)
    {
        $estMesDemandes = false;
        $filtres = ListesPaginees::filtres($request);
        $user_id = Auth::user()->id;
        $user = Auth::user();
        if ($user->hasRole(['Gestionnaire', 'SuperAdmin'])) {
            // E2 : chargement anticipé (évite une requête par ligne de la liste).
            $demandes = Demande::with(['user', 'articles.article'])->where('archiver', 0)->where(
                'validation_superieur',
                1
            )
                ->ordreChronologique();
            // Point 3 : pagination et filtres côté serveur (volume non borné).
            $demandes = ListesPaginees::paginer(ListesPaginees::filtrerDemandes($demandes, $filtres));
            return view('demandes.index', compact('demandes', 'filtres'));
        } else {
            // Socle des droits (N-04) : les demandes de l'utilisateur (user_id), et
            // non la demande dont l'identifiant est égal au sien.
            $demandes = ListesPaginees::paginer(ListesPaginees::filtrerDemandes(
                Demande::with(['user', 'articles.article'])->where('archiver', 0)->where('user_id', $user_id)->ordreChronologique(), $filtres));
            return view('demandes.index', compact('demandes', 'estMesDemandes', 'filtres'));
        }
    }

    /*public function mesDemandes()
    {
        $estMesDemandes = true;
        $user_id = auth()->id();
        $user = Auth::user();
        if ($user->hasRole(['Demandeur'])) {
            $demandes = Demande::where('archiver', 0)
                ->where('user_id', $user_id)
                ->get();

            return view('demandes.index', compact('demandes', 'estMesDemandes'));
        }
    }*/


    public function mesDemandes(Request $request)
    {
        $filtres = ListesPaginees::filtres($request);
        $demandes = Demande::with([
            'user',
            'user.agence',
            'user.departement'
        ])
            ->where('user_id', auth()->id())
            ->where('archiver', 0)
            ->ordreChronologique();
        $demandes = ListesPaginees::paginer(ListesPaginees::filtrerDemandes($demandes, $filtres));

        return view(
            'demandes.index',
            [
                'demandes' => $demandes,
                'estMesDemandes' => true,
                'filtres' => $filtres,
            ]
        );
    }




    //Demandes collegues
    public function demandesOrganisation(Request $request)
    {
        $user = auth()->user();
        $filtres = ListesPaginees::filtres($request);

        // N01 (décision validée) : tout membre d'une entité consulte les
        // demandes de son entité, quel que soit son rôle, brouillons compris.
        $demandes = Demande::with([
            'user',
            'user.agence',
            'user.departement',
            'articles.article'
        ])
            ->where('archiver', 0)
            // N03 : même entité de validation (type explicite de l'entité).
            ->whereHas('user', fn ($q) => User::filtrerMemeEntite($q, $user))
            ->ordreChronologique();
        $demandes = ListesPaginees::paginer(ListesPaginees::filtrerDemandes($demandes, $filtres));

        return view('demandes.indexOrganisation', compact('demandes', 'filtres'));
    }

    public function indexGestionnaire()
    {
        $user = Auth::user();
        if ($user->hasRole(['Gestionnaire'])) {

            $enAttente = Demande::with(
                'user',
                'articles.article'
            )
                ->where(
                    'statut',
                    'En attente gestionnaire'
                )
                ->where(
                    'archiver',
                    0
                )
                // D3 : dernier événement du journal (repère des demandes revenues
                // après un rejet final), sans requête par ligne.
                ->addSelect(['derniere_action_journal' => \App\Models\HistoriqueDemande::select('action')
                    ->whereColumn('demande_id', 'demandes.id')->orderByDesc('id')->limit(1)])
                ->ordreChronologique()
                ->get();

            $traitees = Demande::with(
                'user',
                'articles.article'
            )
                ->where(
                    'validation_gestionnaire',
                    1
                )
                ->where(
                    'validation_finale',
                    0
                )
                ->where(
                    'archiver',
                    0
                )
                ->ordreChronologique()
                ->get();

            $rejetees = Demande::with(
                'user',
                'articles.article'
            )
                // Anomalie C : rejets ACTUELS du gestionnaire (journal), au lieu de
                // l'ancien statut « Rejetée gestionnaire » que le circuit n'écrit plus.
                ->rejeteeActuellementPar(JournalDemandes::REJET_GESTIONNAIRE)
                ->where(
                    'archiver',
                    0
                )
                ->ordreChronologique()
                ->get();

            $enAttenteLivraison = Demande::with(
                'user',
                'articles.article'
            )
                ->where(
                    'validation_finale',
                    1
                )
                ->where(
                    'archiver',
                    0
                )
                ->where(
                    'statut',
                    'En attente livraison'
                )
                ->ordreChronologique()
                ->get();

            $enAttenteReception = Demande::with(
                'user',
                'articles.article'
            )
                ->where(
                    'validation_finale',
                    1
                )
                ->where(
                    'archiver',
                    0
                )
                ->where(
                    'statut',
                    'En attente réception demandeur'
                )
                ->ordreChronologique()
                ->get();

            $cloturees = Demande::with(
                'user',
                'articles.article'
            )
                ->where(
                    'validation_finale',
                    1
                )
                ->where(
                    'archiver',
                    0
                )
                ->where(
                    'statut',
                    'Livrée - Demande clôturée'
                )
                ->ordreChronologique();
            // Point 3 : historique paginé côté serveur (onglet « Réceptionnées »).
            $cloturees = ListesPaginees::paginer($cloturees, 'page_cloturees', 'cloturees');

            return view(
                'demandes.gestionnaire',
                compact(
                    'enAttente',
                    'traitees',
                    'rejetees',
                    'cloturees',
                    'enAttenteLivraison',
                    'enAttenteReception'
                )
            );
        }
    }

    //Demandes vues par le superieur
    public function demandesSuperieur()
    {
        $superieur = auth()->user();

        $baseQuery = Demande::with([
            'user',
            'user.agence',
            'user.departement'
        ])
            ->ordreChronologique()
            // N03 + Q3 : son entité de validation, plus les entités dont il
            // assure l'intérim.
            ->whereHas('user', fn ($q) => User::filtrerEntitesDeValidation($q, $superieur));

        // Q3 : la demande d'un supérieur est à valider par un AUTRE supérieur
        // habilité ; elle n'apparaît pas dans sa propre liste « à valider ».
        $enAttente = (clone $baseQuery)
            ->where(
                'statut',
                'En attente supérieur'
            )->where(
                'archiver',
                0
            )
            ->where('user_id', '!=', $superieur->id)
            ->ordreChronologique()
            ->get();

        $validees = (clone $baseQuery)
            ->where(
                'validation_superieur',
                1
            )->where(
                'archiver',
                0
            )
            ->ordreChronologique();
        // Point 3 : historique paginé côté serveur (onglet « Validées »).
        $validees = ListesPaginees::paginer($validees, 'page_validees', 'validees');

        // Anomalie C : rejets ACTUELS du niveau supérieur, dans son périmètre
        // (journal), au lieu de l'ancien statut « Rejetée » jamais écrit.
        $rejetees = (clone $baseQuery)
            ->rejeteeActuellementPar(JournalDemandes::REJET_SUPERIEUR)->where(
                'archiver',
                0
            )
            ->ordreChronologique()
            ->get();

        return view(
            'demandes.indexSuperieur',
            compact(
                'enAttente',
                'validees',
                'rejetees'
            )
        );
    }

    /**
     * Valideur supérieur attendu pour un demandeur : un titulaire de son
     * entité autre que lui-même ; à défaut, le remplaçant temporaire en
     * vigueur (Q3). Null si personne d'autre n'est habilité.
     */
    private function superieurPour(?User $demandeur): ?User
    {
        $entite = $demandeur?->entiteDeValidation();

        if ($entite === null) {
            return null;
        }

        // Décision du 01/12/2026 : un titulaire remplacé n'est pas attribué ;
        // son remplaçant de la même entité l'est à sa place.
        return DesignationSuperieur::titulaires($entite, $demandeur->id)->first(fn (User $u) => ! GestionInterims::estSuspendu($u))
            ?? GestionInterims::remplacantEnVigueur($entite, $demandeur->id);
    }

    /** Q3 §4.3 : le demandeur est le seul validateur supérieur de son entité. */
    private function estSeulValidateurDeSonEntite(User $demandeur): bool
    {
        $entite = $demandeur->entiteDeValidation();

        return $entite !== null
            && DesignationSuperieur::titulaires($entite)->pluck('id')->all() === [$demandeur->id];
    }

    public const MESSAGE_SECOND_VALIDATEUR = 'Aucun autre validateur supérieur n’est désigné pour votre entité : l’administrateur doit désigner un deuxième validateur ou un remplaçant temporaire pour que cette demande puisse être validée.';

    public function create()
    {
        // Refonte : les articles se saisissent sur la page de création (D2 :
        // catalogue des articles paramétrés et non archivés).
        $articles = Article::eligiblesCatalogue()->orderBy('libelle')->get(['id', 'libelle']);

        return view('demandes.create', compact('articles'));
    }

    /**
     * Refonte : validation de l'en-tête et, le cas échéant, des lignes saisies
     * sur la même page, en une fois (toutes les erreurs sont rendues ensemble).
     *
     * @param  list<int>  $articlesDejaPresents
     * @return array{0: array, 1: array}  [en-tête validé, lignes validées]
     */
    private function validerSaisie(Request $request, bool $avecLignes, array $articlesDejaPresents = []): array
    {
        $regles = self::REGLES_DEMANDE;
        $messages = self::MESSAGES_DEMANDE;
        $donnees = $request->only(['objet', 'description']);
        $lignes = [];

        if ($avecLignes) {
            $lignes = LignesSaisies::depuis($request, ['article_id', 'quantite']);
            $donnees['lignes'] = $lignes ?? LignesDemande::MESSAGE_LIGNES_INVALIDES;
            $regles += LignesDemande::regles();
            $messages += LignesDemande::messages();
        }

        $validateur = Validator::make($donnees, $regles, $messages);

        if ($avecLignes) {
            app(LignesDemande::class)->controler($validateur, $lignes ?? [], $articlesDejaPresents);
        }

        $valide = $validateur->validate();

        return [$valide, $lignes ?? []];
    }

    /** E2 (E-05) : règles serveur de la création et de la modification d'une demande. */
    public const REGLES_DEMANDE = [
        'objet' => ['required', 'string', 'max:255'],
        'description' => ['nullable', 'string', 'max:5000'],
    ];

    public const MESSAGES_DEMANDE = [
        'objet.required' => 'L’objet de la demande est obligatoire.',
        'objet.string' => 'L’objet de la demande doit être un texte.',
        'objet.max' => 'L’objet de la demande ne peut pas dépasser 255 caractères.',
        'description.string' => 'La description doit être un texte.',
        'description.max' => 'La description ne peut pas dépasser 5 000 caractères.',
    ];

    public function store(Request $request)
    {
        // E2 (E-05) : validation serveur, avant toute écriture. Refonte : les
        // lignes saisies sur la page sont contrôlées avec l'en-tête (mêmes
        // règles que l'ajout ligne par ligne).
        [$valide, $lignes] = $this->validerSaisie($request, true);

        $user = auth()->user();

        // N03 + Q3 : supérieur désigné de la même entité de validation (type
        // explicite de l'entité, plus aucune comparaison de nom), jamais le
        // demandeur lui-même.
        $superieur = $this->superieurPour($user);

        // Q3 §4.3 : un supérieur seul dans son entité crée sa demande
        // normalement ; l'absence d'un autre valideur est signalée. Sans aucun
        // supérieur dans l'entité, la règle existante est conservée.
        $seulValidateur = ! $superieur && $this->estSeulValidateurDeSonEntite($user);

        if (!$superieur && ! $seulValidateur) {
            return back()->withInput()->with(
                'error',
                'Aucun supérieur défini'
            );
        }

        // D6 : la création et son événement de journal sont atomiques. Refonte :
        // l'en-tête et toutes ses lignes sont enregistrés dans la même
        // transaction (tout ou rien), sans aucun mouvement de stock ; la date
        // est imposée par le système (jour de la création).
        [$demande, $alertes] = DB::transaction(function () use ($valide, $superieur, $lignes) {
            $demande = Demande::create([
                'date' => Carbon::today(),
                'objet' => $valide['objet'],
                'description' => $valide['description'] ?? null,
                'user_id' => auth()->id(),
                'superieur_id' => $superieur?->id,
                'statut' => 'En préparation',
            ]);

            $this->journal()->consigner($demande, JournalDemandes::CREATION, null);

            return [$demande, app(LignesDemande::class)->creer($demande, $lignes)];
        });

        $confirmation = $seulValidateur ? 'Demande créée. '.self::MESSAGE_SECOND_VALIDATEUR : 'Demande créée';

        if ($lignes === []) {
            // A1 : message d'accompagnement, posé uniquement après une création
            // sans article (message ponctuel : affiché une seule fois).
            return redirect()->route('mes.demandes')
                ->with('success', $confirmation)
                ->with('accompagnement', self::MESSAGE_APRES_CREATION);
        }

        // Avec des articles : le détail de la demande, d'où elle se soumet.
        $reponse = redirect()->route('demandes.show', $demande)
            ->with('success', $confirmation.' avec '.count($lignes).' article'.(count($lignes) > 1 ? 's' : '').'.')
            ->with('info', self::MESSAGE_SOUMISSION_A_FAIRE);

        $avertissement = LignesDemande::avertissement($alertes);

        return $avertissement ? $reponse->with('warning', $avertissement) : $reponse;
    }

    /** Refonte : la soumission reste une étape distincte, après l'enregistrement. */
    public const MESSAGE_SOUMISSION_A_FAIRE = 'La demande est enregistrée « En préparation » : vérifiez-la puis soumettez-la pour la transmettre à votre supérieur.';

    public function edit($id)
    {
        $demande = $this->trouverParIdentifiantPublic(Demande::class, $id);

        // Socle des droits : propriétaire ou SuperAdmin (règle de l'interface),
        // tant que le supérieur n'a pas validé.
        $this->authorize('update', $demande);

        // D14 : ancienne URL numérique, une fois l'accès vérifié -> URL ULID (302).
        if ($redirection = $this->versUrlCanonique($demande, $id)) {
            return $redirection;
        }

        // Refonte : lignes modifiables sur la même page (mêmes conditions que
        // l'ajout ligne par ligne : propriétaire, avant la validation du
        // supérieur). Les articles déjà présents restent proposés même s'ils ne
        // sont plus au catalogue (règle D2).
        $demande->load('articles.article');
        $dejaPresents = $demande->articles->pluck('article_id')->map(fn ($id) => (int) $id)->all();
        $articles = Article::where(fn ($q) => $q->eligiblesCatalogue())
            ->orWhereIn('id', $dejaPresents ?: [0])
            ->orderBy('libelle')
            ->get(['id', 'libelle']);
        $lignesInitiales = $demande->articles->values()->map(fn ($l) => [
            'article_id' => (int) $l->article_id,
            'quantite' => (int) $l->quantite,
        ])->all();

        return view(
            'demandes.edit',
            compact('demande', 'articles', 'lignesInitiales')
        );
    }

    public function update(Request $request, $id)
    {
        // Socle des droits (P0-04) : propriétaire ou SuperAdmin, avant
        // validation du supérieur.
        $demande = $this->trouverParIdentifiantPublic(Demande::class, $id);
        $this->authorize('update', $demande);

        // E2 (E-05) : même validation serveur qu'à la création. Refonte : les
        // lignes sont traitées seulement si le formulaire les transmet
        // (marqueur avec_lignes) ; sinon seul l'en-tête change, comme avant.
        $avecLignes = $request->has(LignesSaisies::MARQUEUR);
        $dejaPresents = $avecLignes
            ? ArticleDemande::where('demande_id', $demande->id)->pluck('article_id')->map(fn ($id) => (int) $id)->all()
            : [];
        [$valide, $lignes] = $this->validerSaisie($request, $avecLignes, $dejaPresents);

        // N03 : même règle qu'à la création, appliquée au DEMANDEUR (et non à
        // l'utilisateur qui modifie, qui peut être un SuperAdmin).
        $demandeur = $demande->user;
        $superieur = $this->superieurPour($demandeur);

        if (!$superieur && ! ($demandeur && $this->estSeulValidateurDeSonEntite($demandeur))) {
            return back()->withInput()->with(
                'error',
                'Aucun supérieur défini.'
            );
        }

        // Refonte : en-tête et lignes dans une seule transaction, demande
        // verrouillée (sérialisée avec la validation du supérieur et avec les
        // modifications ligne par ligne) ; conditions revérifiées sous verrou.
        return DB::transaction(function () use ($demande, $valide, $superieur, $avecLignes, $lignes) {
            $demande = Demande::whereKey($demande->id)->lockForUpdate()->firstOrFail();

            if ((int) $demande->user_id !== (int) auth()->id() || $demande->validation_superieur) {
                return back()->withInput()->with('error', 'Cette demande ne peut plus être modifiée.');
            }

            $avant = ['objet' => $demande->objet, 'description' => $demande->description];

            $demande->update([
                'objet' => $valide['objet'],
                'description' => $valide['description'] ?? null,
                'superieur_id' => $superieur?->id,
            ]);

            // Arbitrage métier : après la soumission, toute modification de
            // l'en-tête est journalisée (auteur, date et heure, champ, ancienne
            // et nouvelle valeur), dans la même transaction. En préparation,
            // rien n'est journalisé (brouillon), comme pour les lignes.
            $this->journaliserEnTete($demande, $avant);

            $alertes = $avecLignes ? app(LignesDemande::class)->synchroniser($demande, $lignes) : [];

            $reponse = redirect()->route('mes.demandes')
                ->with('success', 'Demande mise à jour');
            $avertissement = LignesDemande::avertissement($alertes);

            return $avertissement ? $reponse->with('warning', $avertissement) : $reponse;
        });
    }

    /** Libellés des champs de l'en-tête suivis par le journal. */
    public const CHAMPS_ENTETE = ['objet' => 'Objet', 'description' => 'Description'];

    /**
     * Arbitrage métier : journal des modifications de l'en-tête d'une demande
     * déjà soumise. Un seul événement par enregistrement, listant chaque champ
     * modifié avec son ancienne et sa nouvelle valeur ; l'auteur, la date et
     * l'heure sont ceux de l'événement (JournalDemandes::consigner).
     *
     * @param  array<string, ?string>  $avant
     */
    private function journaliserEnTete(Demande $demande, array $avant): void
    {
        if ($demande->statut === 'En préparation') {
            return;
        }

        $champs = [];
        foreach (self::CHAMPS_ENTETE as $champ => $libelle) {
            $ancienne = $avant[$champ] ?? null;
            $nouvelle = $demande->{$champ};
            if ((string) $ancienne !== (string) $nouvelle) {
                $champs[] = ['champ' => $champ, 'libelle' => $libelle, 'avant' => $ancienne, 'apres' => $nouvelle];
            }
        }

        if ($champs !== []) {
            $this->journal()->consigner($demande, JournalDemandes::MODIFICATION_ENTETE, $demande->statut, null, ['champs' => $champs]);
        }
    }

    // public function show($id)
    // {
    //     $demande = Demande::findOrFail($id);
    //     return view('demandes.show', compact('demande'));
    // }

    // public function show($id)
    // {

    //     $demande = Demande::with('articles.article')->findOrFail($id);
    //     $articles = Article::all();

    //     return view('demandes.show', compact('demande', 'articles'));
    // }

    public function show($id)
    {
        $user = auth()->user();

        // D2 : catalogue des articles paramétrés et non archivés, quel que soit
        // leur stock (le stock n'est plus un critère d'exclusion).
        $articles = Article::eligiblesCatalogue()
            ->orderBy('libelle')
            ->get(['id', 'libelle']);

        $demande = $this->trouverParIdentifiantPublic(Demande::class, $id, fn ($q) => $q->with([
            'user',
            'articles.article',
            'historique',
        ]));

        abort_unless(
            $user->peutVoirDemande($demande),
            403,
            'Vous n\'êtes pas autorisé à consulter cette demande.'
        );

        // D14 : ancienne URL numérique, une fois l'accès vérifié -> URL ULID (302).
        if ($redirection = $this->versUrlCanonique($demande, $id)) {
            return $redirection;
        }

        return view(
            'demandes.show',
            compact(
                'demande',
                'articles'
            )
        );
    }

    public const MESSAGE_ARCHIVAGE_APRES_LIVRAISON = 'Une demande livrée ne peut pas être archivée : elle reste consultable avec ses mouvements de stock.';

    /**
     * Archivage (aucune suppression physique). Socle des droits (P0-04) :
     * réservé au SuperAdmin. E2 (M-03) : motif obligatoire, journalisé ;
     * interdit après la livraison. Aucun mouvement de stock.
     */
    public function destroy(Request $request, $id)
    {
        $demande = $this->trouverParIdentifiantPublic(Demande::class, $id);
        $this->authorize('delete', $demande);

        if ($demande->estLivree()) {
            return back()->with('error', self::MESSAGE_ARCHIVAGE_APRES_LIVRAISON);
        }

        [$motif, $erreur] = JournalDemandes::validerMotif($request->input('motif_archivage'), 'Le motif de l’archivage');
        if ($erreur) {
            return back()->with('error', $erreur);
        }

        return DB::transaction(function () use ($demande, $motif) {
            $demande = Demande::whereKey($demande->id)->lockForUpdate()->firstOrFail();
            if ($demande->archiver) {
                return redirect()->route('demandes.index')->with('success', 'Demande déjà archivée.');
            }
            if ($demande->estLivree()) {
                return back()->with('error', self::MESSAGE_ARCHIVAGE_APRES_LIVRAISON);
            }

            $demande->update(['archiver' => 1]);
            $this->journal()->consigner($demande, JournalDemandes::ARCHIVAGE, $demande->statut, $motif);

            return redirect()->route('demandes.index')->with('success', 'Demande archivée.');
        });
    }

    // E2 (A-32) : DemandeController::destroyArticle, sans route, supprimé (code mort).

    //Rejet gestionnaire
    public function rejeterGestionnaire(
        Request $request,
        $id
    ) {
        return DB::transaction(function () use ($request, $id) {
            $demande = $this->trouverParIdentifiantPublicVerrouille(Demande::class, $id);

            // Socle des droits : gestionnaire (ou SuperAdmin), jamais sur sa
            // propre demande ; seulement en attente du gestionnaire (interface).
            $this->authorize('deciderGestionnaire', $demande);
            abort_unless($demande->statut === 'En attente gestionnaire', 403);

            // D5 : motif obligatoire, contrôlé côté serveur, avant toute écriture.
            [$motif, $erreur] = JournalDemandes::validerMotif($request->commentaire);
            if ($erreur) {
                return back()->with('error', $erreur);
            }

            $statutAvant = $demande->statut;

            // Décision validée : une demande rejetée retourne « En préparation »
            // pour correction et nouvelle soumission. La colonne historique
            // commentaire_gestionnaire reste alimentée (D10) ; le journal est la
            // référence (D6, D7).
            $demande->update([
                'commentaire_gestionnaire' => $motif,
                'statut' => 'En préparation',
                'validation_superieur' => 0,
                'validation_gestionnaire' => 0,
                'validation_finale' => 0,
            ]);

            $this->journal()->consigner($demande, JournalDemandes::REJET_GESTIONNAIRE, $statutAvant, $motif);

            return back()->with(
                'success',
                'Demande rejetée.'
            );
        });
    }


    //Validation
    // public function valider($id)
    // {
    //     $demande = Demande::findOrFail($id);

    //     if ($demande->validation) {
    //         return back()->with('error', 'Demande déjà validée');
    //     }

    //     $demande->update([
    //         'validation_gestionnaire' => 1
    //     ]);

    //     return back()->with('success', 'Demande validée');
    // }

    //Validation gestionnaire
    public function valider(Request $request, $id)
    {
        return DB::transaction(function () use ($request, $id) {
            $demande = $this->trouverParIdentifiantPublicVerrouille(Demande::class, $id);

            // Socle des droits : gestionnaire (ou SuperAdmin), jamais sur sa
            // propre demande.
            $this->authorize('deciderGestionnaire', $demande);

            // La demande doit avoir été validée par le supérieur.
            if (! $demande->validation_superieur) {
                return back()->with(
                    'error',
                    'La demande n’a pas encore été validée complètement.'
                );
            }

            // D-4 : plus aucune modification des quantités après la livraison.
            if ($demande->livraison) {
                return back()->with(
                    'error',
                    'La demande est déjà validée définitivement'
                );
            }

            /*
            Interdire uniquement si
            validation finale déjà faite
            */

            if ($demande->validation_finale) {

                return back()->with(
                    'error',
                    'La demande est déjà validée définitivement'
                );
            }

            // D5 : étape respectée, y compris par accès direct à la route :
            // saisie à l'étape du gestionnaire (y compris après un rejet final),
            // ou modification motivée avant la validation finale.
            abort_unless(in_array($demande->statut, ['En attente gestionnaire', 'En attente validation finale', 'En attente accord demandeur'], true), 403);

            // C1 : demande vide refusée (message métier maîtrisé, plus d'erreur
            // 500), quantités accordées contrôlées AVANT toute écriture.
            $lignes = ArticleDemande::where('demande_id', $demande->id)->lockForUpdate()->get();

            if ($lignes->isEmpty()) {
                return back()->with('error', 'Cette demande ne contient aucun article.');
            }

            $quantitesAccordees = $request->input('quantite_accordee');

            if (! is_array($quantitesAccordees) || $quantitesAccordees === []) {
                return back()->with('error', 'Veuillez saisir les quantités accordées.');
            }

            foreach ($quantitesAccordees as $articleId => $quantite) {
                // Seules les lignes de CETTE demande peuvent être modifiées.
                if (! $lignes->contains('article_id', (int) $articleId)) {
                    abort(403);
                }

                // Quantité négative ou non entière refusée ; 0 reste permis
                // (décision D-2 : aucun mouvement pour cette ligne).
                if (filter_var($quantite, FILTER_VALIDATE_INT) === false || (int) $quantite < 0) {
                    return back()->with('error', 'La quantité accordée doit être un nombre entier positif ou nul.');
                }

                // D4 (décision validée) : jamais plus que la quantité demandée,
                // contrôlé côté serveur, indépendamment du formulaire.
                $ligne = $lignes->firstWhere('article_id', (int) $articleId);

                if ((int) $quantite > (int) $ligne->quantite) {
                    return back()->with('error', sprintf(
                        'La quantité accordée pour « %s » (%d) ne peut pas dépasser la quantité demandée (%d).',
                        optional($ligne->article)->libelle ?? 'article',
                        (int) $quantite,
                        (int) $ligne->quantite
                    ));
                }
            }

            // S-13 : le message distingue la première saisie d'une modification.
            $premiereSaisie = ! $demande->validation_gestionnaire;
            // D3 : demande revenue au gestionnaire après un rejet final (journal).
            $apresRejetFinal = $this->journal()->estRetourneeApresRejetFinal($demande);
            $statutAvant = $demande->statut;

            // D8 : anciennes et nouvelles valeurs de chaque ligne saisie. Changer
            // une quantité DÉJÀ accordée (y compris la ramener à zéro) est une
            // décision volontaire du gestionnaire : motif obligatoire, journalisé.
            // Les quantités demandées ne sont jamais touchées.
            $lignesSaisies = [];
            foreach ($quantitesAccordees as $articleId => $quantite) {
                $ligne = $lignes->firstWhere('article_id', (int) $articleId);
                $lignesSaisies[] = [
                    'article_id' => (int) $articleId,
                    'article' => optional($ligne->article)->libelle,
                    'quantite_demandee' => (int) $ligne->quantite,
                    'avant' => $ligne->quantite_accordee === null ? null : (int) $ligne->quantite_accordee,
                    'apres' => (int) $quantite,
                ];
            }
            $quantitesModifiees = collect($lignesSaisies)
                ->filter(fn ($l) => $l['avant'] !== null && $l['avant'] !== $l['apres'])
                ->isNotEmpty();

            // Correctif final D3 : une quantité attribuée (nouvelle ou modifiée)
            // ne dépasse jamais le stock disponible AU MOMENT de l'attribution.
            // Les articles sont relus sous verrou (même ordre que la livraison :
            // demande, lignes, articles par identifiant croissant), ce qui
            // sérialise la saisie avec toute modification concurrente du stock.
            // Une quantité conservée et non modifiée (D4) n'est pas recontrôlée :
            // le contrôle réel reste celui de la livraison.
            $stocks = Article::whereIn('id', array_column($lignesSaisies, 'article_id'))
                ->orderBy('id')
                ->lockForUpdate()
                ->pluck('stock_disponible', 'id');

            foreach ($lignesSaisies as $l) {
                $attribuee = $l['avant'] === null || $l['avant'] !== $l['apres'];
                $stock = (int) ($stocks[$l['article_id']] ?? 0);

                if ($attribuee && $l['apres'] > $stock) {
                    return back()->with('error', sprintf(
                        'La quantité accordée pour « %s » (%d) dépasse le stock disponible (%d).',
                        $l['article'] ?? 'article',
                        $l['apres'],
                        $stock
                    ));
                }
            }

            $motifModification = null;
            if ($quantitesModifiees) {
                [$motifModification, $erreur] = JournalDemandes::validerMotif(
                    $request->input('motif_modification'),
                    'Le motif de la modification des quantités accordées'
                );
                if ($erreur) {
                    return back()->with('error', $erreur);
                }
            }

            foreach (
                $quantitesAccordees
                as $articleId => $quantite
            ) {

                DB::table('article_demande')

                    ->where(
                        'demande_id',
                        $demande->id
                    )

                    ->where(
                        'article_id',
                        $articleId
                    )

                    ->update([

                        'quantite_accordee' => (int) $quantite

                    ]);

                $demande->update([

                    'statut' => 'En attente validation finale',
                    'commentaire_validation_finale' => null,
                    'validation_finale' => false,

                ]);
            }

            /*
            Première validation seulement
            */

            if (
                !$demande->validation_gestionnaire
            ) {

                $demande->update([

                    'validation_gestionnaire' => 1,

                    'gestionnaire_id' => auth()->id(),

                    'date_validation_gestionnaire' => now(),

                    'statut' => 'En attente validation finale',

                    'commentaire_validation_finale' => null,
                    'validation_finale' => false,

                ]);
            }

            // D6 et D8 : validation du gestionnaire, ou modification motivée des
            // quantités déjà accordées ; une resaisie identique n'est pas une
            // décision et n'est pas journalisée.
            // D3 : après un rejet final, la transmission au valideur final est
            // toujours tracée comme une nouvelle soumission (quantités et motif
            // de modification éventuel), distincte de la première validation.
            if ($apresRejetFinal) {
                $this->journal()->consigner(
                    $demande,
                    JournalDemandes::NOUVELLE_SOUMISSION_FINALE,
                    $statutAvant,
                    $motifModification,
                    ['lignes' => $lignesSaisies, 'quantites_modifiees' => $quantitesModifiees]
                );

                return back()->with('success', 'Demande corrigée et transmise à nouveau au valideur final.');
            }

            if ($premiereSaisie || $quantitesModifiees) {
                $this->journal()->consigner(
                    $demande,
                    $premiereSaisie ? JournalDemandes::VALIDATION_GESTIONNAIRE : JournalDemandes::MODIFICATION_QUANTITES,
                    $statutAvant,
                    $motifModification,
                    ['lignes' => $lignesSaisies, 'quantites_modifiees' => $quantitesModifiees]
                );
            }

            return back()->with(

                'success',

                $premiereSaisie
                    ? 'Quantités accordées enregistrées'
                    : 'Quantités accordées modifiées'

            );
        });
    }

    //Livraison
    /**
     * L1-4b : livraison atomique, intégrale, unique et sûre en concurrence.
     *
     * Le système exécute exactement les quantités accordées par le gestionnaire
     * (à défaut, la quantité demandée, règle existante) ; il ne les modifie
     * jamais. Tout est contrôlé, sous verrou, avant la première écriture, et
     * toute erreur annule l'ensemble (une seule transaction).
     *
     * Ordre des verrous : demande, puis lignes, puis articles par identifiant
     * croissant (même ordre que la gestion des lignes, L1-4a).
     */
    public function livrer($id)
    {
        return DB::transaction(function () use ($id) {

            // Demande relue sous verrou exclusif : une seconde livraison
            // simultanée attend ici, puis relit l'état réel.
            $demande = $this->trouverParIdentifiantPublicVerrouille(Demande::class, $id);

            // Socle des droits : livraison réservée aux rôles de l'interface
            // (Gestionnaire, SuperAdmin).
            $this->authorize('livrer', $demande);

            // validation complète obligatoire

            if (
                !$demande->validation_gestionnaire
                ||
                !$demande->validation_finale
            ) {
                return back()->with(
                    'error',
                    'La demande n’a pas encore été validée complètement.'
                );
            }
            // déjà livrée

            if ($demande->livraison) {
                return back()->with(
                    'error',
                    'Demande déjà livrée'
                );
            }

            // Rejeu : une sortie de cette demande existe déjà (indicateur
            // « livraison » remis à zéro, ou livraison partielle de l'ancien
            // code). Correctif final D2 : l'origine est reconnue par la source
            // enregistrée (DEMANDE + identifiant interne), et, pour les sorties
            // antérieures, par l'ancien motif exact « Livraison demande N° {id} ».
            // (Le motif des sorties est construit par OrigineOperation::demande,
            // avec OrigineMouvement::motifLivraisonDemande, H2c-4.)

            if (
                $demande->mouvementsDeStock()
                    ->where('type', 'SORTIE')
                    ->exists()
            ) {
                return back()->with(
                    'error',
                    'Demande déjà livrée'
                );
            }

            // Lignes relues sous le verrou, dans leur ordre historique
            $lignes = ArticleDemande::where('demande_id', $demande->id)
                ->orderBy('id')
                ->lockForUpdate()
                ->get();

            if ($lignes->isEmpty()) {
                return back()->with(
                    'error',
                    'Cette demande ne contient aucun article.'
                );
            }

            // Quantité à livrer : la quantité accordée, à défaut la quantité
            // demandée. Négative : refus de toute la livraison, sans message.
            // Nulle : ligne ignorée, aucune sortie. Si toutes les lignes sont
            // nulles, la demande est livrée sans aucun mouvement de stock.
            $aLivrer = [];

            foreach ($lignes as $ligne) {
                $quantiteLivree = (int) ($ligne->quantite_accordee ?? $ligne->quantite);

                if ($quantiteLivree < 0) {
                    return back();
                }

                if ($quantiteLivree > 0) {
                    $aLivrer[] = [$ligne, $quantiteLivree];
                }
            }

            // Besoin total par article (plusieurs lignes du même article)
            $besoins = [];

            foreach ($aLivrer as [$ligne, $quantiteLivree]) {
                $besoins[$ligne->article_id] =
                    ($besoins[$ligne->article_id] ?? 0) + $quantiteLivree;
            }

            // H2c-4 : articles verrouillés par RegistreStock, par identifiant
            // croissant (nouvelle instance à chaque tentative : aucun verrou ni
            // état conservé d'une tentative à l'autre).
            $registre = new RegistreStock();
            $articles = $registre->verrouiller(array_keys($besoins));

            // H2c-4 (anomalie H2c-0) : un article introuvable (supprimé hors de
            // l'application) interrompt la livraison AVANT toute écriture :
            // aucune sortie, aucun statut, aucun journal. Plus aucune ligne
            // ignorée en silence.
            foreach ($aLivrer as [$ligne, $quantiteLivree]) {
                if (! $articles->has($ligne->article_id)) {
                    return back()->with('error', sprintf(self::MESSAGE_ARTICLE_INTROUVABLE, (int) $ligne->article_id));
                }
            }

            // Contrôle de TOUS les besoins avant la moindre écriture (stock
            // disponible relu sous verrou, premier article insuffisant signalé).
            try {
                $registre->controlerDisponibilite($besoins);
            } catch (StockInsuffisant $e) {
                return back()->with(
                    'error',
                    'Stock insuffisant pour ' . $e->libelle
                );
            }

            // H3 (D-02) : chronologie (livraison datée du jour par construction),
            // contrôlée sous verrou pour tous les articles avant toute écriture.
            try {
                $registre->controlerChronologie(array_keys($besoins), OrigineOperation::demande($demande, auth()->id()));
            } catch (DateHorsChronologie $e) {
                return back()->with('error', $e->getMessage());
            }

            // Écritures : une sortie par ligne, au format historique
            // (décrément conditionnel et mouvement SORTIE d'origine DEMANDE,
            // écrits ensemble par le registre).
            foreach ($aLivrer as [$ligne, $quantiteLivree]) {
                try {
                    $registre->sortir((int) $ligne->article_id, $quantiteLivree, OrigineOperation::demande($demande, auth()->id()));
                } catch (StockInsuffisant $e) {
                    // Annule toute la transaction, puis affiche le message existant
                    throw new HttpResponseException(
                        back()->with(
                            'error',
                            'Stock insuffisant pour ' . $e->libelle
                        )
                    );
                } catch (DateHorsChronologie $e) {
                    throw new HttpResponseException(back()->with('error', $e->getMessage()));
                }
            }


            $statutAvant = $demande->statut;

            $demande->update([
                'livraison' => 1,
                'date_livraison' => now(),
                'statut' => 'En attente réception demandeur',
                'commentaire_superieur' => null,
                'commentaire_gestionnaire' => null,
                'commentaire_validation_finale' => null,
            ]);

            // D6 : la livraison est journalisée dans la même transaction (le
            // journal, lui, n'est jamais effacé). Une tentative relancée après
            // un conflit n'y laisse aucune trace.
            $this->journal()->consigner($demande, JournalDemandes::LIVRAISON, $statutAvant, null, [
                'lignes' => array_map(fn ($l) => [
                    'article_id' => (int) $l[0]->article_id,
                    'article' => optional($articles->get($l[0]->article_id))->libelle,
                    'quantite_livree' => $l[1],
                ], $aLivrer),
            ]);

            return back()->with(
                'success',
                'Demande livrée'
            );
        }, 3);
    }

    //Validation du superieur
    public function validerSuperieur($id)
    {
        return DB::transaction(function () use ($id) {
            $demande = $this->trouverParIdentifiantPublicVerrouille(Demande::class, $id, fn ($q) => $q->with('user'));

            // Socle des droits : supérieur hiérarchique du demandeur (rôle
            // Superieur, même entité), jamais sur sa propre demande.
            $this->authorize('deciderSuperieur', $demande);

            if ($demande->validation_superieur) {
                return back()->with(
                    'error',
                    'Demande déjà validée'
                );
            }

            abort_unless($demande->statut === 'En attente supérieur', 403);

            $statutAvant = $demande->statut;

            $demande->update([
                'validation_superieur' => 1,
                'superieur_id' => auth()->id(),
                'date_validation_superieur' => now(),
                'statut' => 'En attente gestionnaire'
            ]);

            $this->journal()->consigner($demande, JournalDemandes::VALIDATION_SUPERIEUR, $statutAvant);

            return back()->with(
                'success',
                'Demande validée.'
            );
        });
    }

    //Rejet du superieur
    public function rejeterSuperieur(Request $request, $id)
    {
        return DB::transaction(function () use ($request, $id) {
            $demande = $this->trouverParIdentifiantPublicVerrouille(Demande::class, $id, fn ($q) => $q->with('user'));

            $this->authorize('deciderSuperieur', $demande);
            abort_unless($demande->statut === 'En attente supérieur', 403);

            // D5 : motif obligatoire, contrôlé côté serveur, avant toute écriture.
            [$motif, $erreur] = JournalDemandes::validerMotif($request->commentaire);
            if ($erreur) {
                return back()->with('error', $erreur);
            }

            $statutAvant = $demande->statut;

            // Décision validée : retour « En préparation » après un rejet.
            $demande->update([
                'validation_superieur' => 0,
                'commentaire_superieur' => $motif,
                'statut' => 'En préparation'
            ]);

            $this->journal()->consigner($demande, JournalDemandes::REJET_SUPERIEUR, $statutAvant, $motif);

            return back()->with(
                'success',
                'Demande rejetée.'
            );
        });
    }

    //Confirmation demandeur
    public function confirmerReception(Request $request, $id)
    {
        $request->validate([
            'commentaire' => 'required|string|max:1000',
        ]);

        $user = auth()->user();

        // D6 : confirmation et événement de journal atomiques, demande verrouillée.
        return DB::transaction(function () use ($request, $user, $id) {
            $demande = $this->trouverParIdentifiantPublicVerrouille(Demande::class, $id, fn ($q) => $q->with('user'));

            abort_unless(
                $user->peutConfirmerReception($demande),
                403,
                'Vous n\'êtes pas autorisé à confirmer cette réception.'
            );

            $statutAvant = $demande->statut;

            $demande->update([
                'confirmation_reception' => 1,
                'date_reception'         => now(),
                'reception_par'          => auth()->id(),
                'commentaire_reception' => $request->commentaire,
                'statut' => 'Livrée - Demande clôturée'
            ]);

            $this->journal()->consigner($demande, JournalDemandes::RECEPTION, $statutAvant, $request->commentaire);

            return back()->with(
                'success',
                'Réception confirmée avec succès.'
            );
        });
    }

    // VUE Validation finale
    public function validationFinaleIndex()
    {
        $enAttente = Demande::with(
            'user',
            'articles.article'
        )
            ->where(
                'validation_gestionnaire',
                1
            )
            ->where(
                'validation_finale',
                0
            )
            ->where(
                'archiver',
                0
            )->whereNotIn(
                'statut',
                [
                    'Rejetée validation finale',
                    'Rejetée gestionnaire'
                ]
            )
            ->ordreChronologique()
            ->get();

        $validees = Demande::with(
            'user',
            'articles.article'
        )
            ->where(
                'validation_finale',
                1
            )
            ->where(
                'archiver',
                0
            )
            ->ordreChronologique();
        // Point 3 : historique paginé côté serveur (onglet « Validées »).
        $validees = ListesPaginees::paginer($validees, 'page_validees', 'validees');

        $rejetees = Demande::with(
            'user',
            'articles.article'
        )
            // Anomalie C : rejets ACTUELS de la validation finale (journal), au
            // lieu de l'ancien statut « Rejetée validation finale » jamais écrit.
            ->rejeteeActuellementPar(JournalDemandes::REJET_FINAL)
            ->where(
                'archiver',
                0
            )
            ->ordreChronologique()
            ->get();

        return view(
            'demandes.validationFinale.index',
            compact(
                'enAttente',
                'validees',
                'rejetees'
            )
        );
    }

    //Rejet validateur finale
    public function rejeterFinale(
        Request $request,
        $id
    ) {
        return DB::transaction(function () use ($request, $id) {
            $demande = $this->trouverParIdentifiantPublicVerrouille(Demande::class, $id);

            // Socle des droits : valideur final, jamais sur sa propre demande ;
            // seulement en attente de validation finale, jamais après livraison.
            $this->authorize('deciderFinale', $demande);
            abort_unless(
                $demande->statut === 'En attente validation finale'
                && ! $demande->validation_finale
                && ! $demande->livraison,
                403
            );

            // D5 : motif obligatoire, contrôlé côté serveur, avant toute écriture.
            [$motif, $erreur] = JournalDemandes::validerMotif($request->motif_rejet);
            if ($erreur) {
                return back()->with('error', $erreur);
            }

            $statutAvant = $demande->statut;

            // D2 (décision Q1) : le rejet final revient au GESTIONNAIRE, au statut
            // existant « En attente gestionnaire » ; le journal (dernier événement
            // = rejet_final) distingue ce cas. La validation du supérieur reste
            // acquise. D4 : les quantités accordées sont CONSERVÉES (aucune
            // écriture sur les lignes) ; le gestionnaire les corrige (motif
            // obligatoire si elles changent) puis transmet à nouveau, ou rejette
            // la demande vers le demandeur.
            $demande->update([
                'validation_finale' => 0,
                'validation_gestionnaire' => 0,
                'commentaire_validation_finale' => $motif,
                'statut' => JournalDemandes::statutApresRejet(JournalDemandes::REJET_FINAL),
            ]);

            $this->journal()->consigner($demande, JournalDemandes::REJET_FINAL, $statutAvant, $motif);

            return back()->with(
                'success',
                'Demande rejetée.'
            );
        });
    }

    //Validation finale
    public function validationFinale($id)
    {
        return DB::transaction(function () use ($id) {
            $demande = $this->trouverParIdentifiantPublicVerrouille(Demande::class, $id);

            // Socle des droits : valideur final, jamais sur sa propre demande.
            $this->authorize('deciderFinale', $demande);

            if ($demande->validation_finale || $demande->livraison) {
                return back()
                    ->with(
                        'error',
                        'Demande déjà validée'
                    );
            }

            // La validation du gestionnaire doit précéder la validation finale.
            if (! $demande->validation_gestionnaire) {
                return back()->with(
                    'error',
                    'La demande n’a pas encore été validée complètement.'
                );
            }

            abort_unless($demande->statut === 'En attente validation finale', 403);

            $statutAvant = $demande->statut;

            $demande->update([
                'validation_finale' => 1,
                'validateur_final_id' => auth()->id(),
                'date_validation_finale' => now(),
                'statut' => 'En attente livraison'
            ]);

            $this->journal()->consigner($demande, JournalDemandes::VALIDATION_FINALE, $statutAvant);

            return back()
                ->with(
                    'success',
                    'Validation finale effectuée'
                );
        });
    }

    /**
     * Q8 : étape « valider-demandeur » (bouton « Accepter » des vues « Mes
     * demandes », déjà présent, pour le statut « En attente accord
     * demandeur »). Le demandeur accepte les quantités accordées par le
     * gestionnaire ; la demande reprend le circuit à l'étape qui suit la
     * décision du gestionnaire : la validation finale.
     *
     * Ce qui fait ENTRER une demande dans ce statut n'est pas encore décidé
     * (arbitrage demandé) : aucune transition existante n'y conduit. La
     * méthode est néanmoins complète et sûre : demandeur seulement, état
     * exigé, transaction et verrou ; elle ne renvoie plus d'erreur 500.
     */
    public function validerDemandeur($id)
    {
        return DB::transaction(function () use ($id) {
            $demande = $this->trouverParIdentifiantPublicVerrouille(Demande::class, $id);

            $this->authorize('accepterQuantites', $demande);

            abort_unless(
                $demande->statut === 'En attente accord demandeur'
                    && $demande->validation_gestionnaire
                    && ! $demande->validation_finale
                    && ! $demande->livraison,
                403
            );

            $demande->update([
                'statut' => 'En attente validation finale',
            ]);

            return back()->with('success', 'Quantités accordées acceptées.');
        });
    }

    //Soumettre une demande
    public function soumettre($id)
    {
        // D6 : soumission et événement de journal atomiques ; la demande est
        // verrouillée comme pour les autres transitions du circuit.
        return DB::transaction(function () use ($id) {
            $demande = $this->trouverParIdentifiantPublicVerrouille(Demande::class, $id);

            // Vérifier que l'utilisateur est le propriétaire
            if ($demande->user_id != auth()->id()) {
                abort(403);
            }

            // Vérifier que la demande est encore en préparation
            if ($demande->statut != 'En préparation') {
                return redirect()->back()->with(
                    'error',
                    'Cette demande ne peut plus être soumise.'
                );
            }

            // Vérifier qu'il existe au moins un article
            if (! $demande->articles()->exists()) {
                return redirect()->back()->with(
                    'error',
                    'Veuillez ajouter au moins un article avant de soumettre la demande.'
                );
            }

            $statutAvant = $demande->statut;

            // Soumettre la demande
            $demande->update([
                'statut' => 'En attente supérieur',
            ]);

            // D7 : après un rejet, la soumission est une « nouvelle soumission » ;
            // l'événement ajouté rend le motif de rejet inactif sans l'effacer.
            $this->journal()->consigner(
                $demande,
                $this->journal()->aDejaEteRejetee($demande) ? JournalDemandes::NOUVELLE_SOUMISSION : JournalDemandes::SOUMISSION,
                $statutAvant
            );

            return redirect()->route('mes.demandes')->with(
                'success',
                'La demande a été soumise au supérieur hiérarchique avec succès.'
            );
        });
    }

    public function exportExcel()
    {
        return Excel::download(
            new DemandesExport,
            'demandes.xlsx'
        );
    }

    //Export CSV
    public function exportCsv()
    {
        return Excel::download(
            new DemandesExport,
            'demandes.csv'
        );
    }
}

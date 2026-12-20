<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use App\Models\ArticleDemande;
use App\Models\Article;
use App\Models\Demande;
use App\Exports\ArticleDemandesExport;
use Maatwebsite\Excel\Facades\Excel;
use Illuminate\Support\Facades\DB;


class ArticleDemandeController extends Controller
{
    /** Messages des contrôles d'une ligne (article obligatoire, quantité). */
    public const MESSAGES_LIGNE = [
        'article_id.required' => 'Veuillez sélectionner un article.',
        'article_id.integer' => 'Veuillez sélectionner un article.',
    ];

    use Concerns\ResoutIdentifiantsPublics;

    public const MESSAGE_AJOUT = 'Article ajouté à la demande.';

    public const MESSAGE_SUPPRESSION = 'Article retiré de la demande.';

    public const MESSAGE_HORS_CATALOGUE = 'Cet article n’est pas disponible au catalogue des demandes.';

    /**
     * D1 et D3 : avertissement informatif, jamais bloquant. Le stock est lu
     * côté serveur ; sa valeur n'est jamais transmise au demandeur.
     */
    public const AVERTISSEMENT_STOCK = 'Le stock disponible est actuellement insuffisant pour la quantité demandée. '
        .'Vous pouvez poursuivre votre demande : la disponibilité sera vérifiée lors de la livraison.';

    private function avecAvertissementStock($reponse, Article $article, int $quantite)
    {
        return $quantite > (int) $article->stock_disponible
            ? $reponse->with('warning', self::AVERTISSEMENT_STOCK)
            : $reponse;
    }

    /**
     * Ajouter un article à une demande
     *
     * L1-4 : réservé au propriétaire de la demande, tant que le supérieur n'a
     * pas validé ; quantité entière strictement positive ; aucun mouvement de
     * stock. La demande est verrouillée pendant l'opération, ce qui la
     * sérialise avec la validation du supérieur et avec un ajout simultané.
     */
    public function store(Request $request)
    {
        return DB::transaction(function () use ($request) {

            $demande = $this->demandeVerrouillee($this->demandeDuFormulaire($request->demande_id));

            if ($refus = $this->refusSiNonModifiable($demande)) {
                return $refus;
            }

            // Article choisi explicitement (aucune présélection côté écran) :
            // une ligne SANS article est refusée avec un message ; un article
            // inexistant reste une ressource introuvable (404, règle L1-4).
            $request->validate([
                'article_id' => 'required|integer',
                'quantite' => 'required|integer|min:1',
            ], self::MESSAGES_LIGNE);

            $article = Article::findOrFail($request->article_id);

            // D2 : seuls les articles du catalogue (paramétrés, non archivés)
            // peuvent être demandés, y compris par une requête construite.
            if (! $article->estEligibleCatalogue()) {
                return back()->withInput()->with('error', self::MESSAGE_HORS_CATALOGUE);
            }

            $existe = ArticleDemande::where('demande_id', $demande->id)
                ->where('article_id', $request->article_id)
                ->exists();

            if ($existe) {
                return back()
                    ->withInput()
                    ->with('error', 'Cet article est déjà présent dans cette demande.');
            }

            // Créer la ligne, sans aucun mouvement de stock. D1 : un stock
            // insuffisant ne bloque plus le demandeur (contrôle à la livraison).
            ArticleDemande::create([
                'demande_id' => $demande->id,
                'article_id' => $request->article_id,
                'quantite' => $request->quantite,
                'archiver' => 0
            ]);

            $this->tracerSiSoumise($demande, 'ajout', $article, null, (int) $request->quantite);

            return $this->avecAvertissementStock(
                back()->with('success', self::MESSAGE_AJOUT),
                $article,
                (int) $request->quantite
            );
        });
    }

    /**
     * Modifier un article de la demande
     *
     * L1-4 : mêmes conditions que l'ajout ; aucun mouvement de stock.
     */
    public function update(
        Request $request,
        $id
    ) {
        $demandeId = $this->demandeDeLaLigne($id);

        return DB::transaction(function () use ($request, $id, $demandeId) {

            $demande = $this->demandeVerrouillee($demandeId);
            $ligne = $this->ligneVerrouillee($id, $demande);

            if ($refus = $this->refusSiNonModifiable($demande)) {
                return $refus;
            }

            $request->validate([

                'article_id' => 'required|exists:articles,id',

                'quantite' => 'required|integer|min:1'

            ]);

            // Vérifier si l'article existe déjà
            // dans la même demande

            $existe = ArticleDemande::where(

                'demande_id',

                $ligne->demande_id

            )
                ->where(

                    'article_id',

                    $request->article_id

                )
                ->where(

                    'id',

                    '!=',

                    $ligne->id

                )
                ->exists();

            if ($existe) {

                return back()->with(

                    'error',

                    'Cet article existe déjà dans la demande.'

                );
            }

            $article = Article::findOrFail(
                $request->article_id
            );

            // D2 : un nouvel article doit appartenir au catalogue. L'article
            // actuel de la ligne reste accepté tel quel (sa quantité peut être
            // corrigée même s'il a été archivé depuis l'ajout).
            if ((int) $request->article_id !== (int) $ligne->article_id && ! $article->estEligibleCatalogue()) {
                return back()->with('error', self::MESSAGE_HORS_CATALOGUE);
            }

            $avant = ['article' => optional($ligne->article)->libelle, 'article_id' => (int) $ligne->article_id, 'quantite' => (int) $ligne->quantite];

            // D1 : plus de blocage lié au stock (contrôle à la livraison).
            $ligne->update([

                'article_id' =>
                $request->article_id,

                'quantite' =>
                $request->quantite

            ]);

            $this->tracerSiSoumise($demande, 'modification', $article, $avant, (int) $request->quantite);

            return $this->avecAvertissementStock(
                back()->with('success', 'Article modifié avec succès.'),
                $article,
                (int) $request->quantite
            );
        });
    }

    /**
     * Supprimer un article de la demande
     *
     * L1-4 : mêmes conditions que l'ajout. La création d'une ligne ne retire
     * rien du stock : sa suppression ne lui restitue donc rien (l'ancienne
     * réincrémentation créait du stock fantôme).
     */
    public function destroy($id)
    {
        $demandeId = $this->demandeDeLaLigne($id);

        return DB::transaction(function () use ($id, $demandeId) {

            $demande = $this->demandeVerrouillee($demandeId);
            $ligne = $this->ligneVerrouillee($id, $demande);

            if ($refus = $this->refusSiNonModifiable($demande)) {
                return $refus;
            }

            $avant = ['article' => optional($ligne->article)->libelle, 'article_id' => (int) $ligne->article_id, 'quantite' => (int) $ligne->quantite];
            $ligne->delete();

            $this->tracerSiSoumise($demande, 'retrait', null, $avant, null);

            return back()->with('success', self::MESSAGE_SUPPRESSION);
        });
    }

    /**
     * Relit la demande avec un verrou exclusif (SELECT ... FOR UPDATE),
     * jusqu'à la fin de la transaction en cours. 404 si elle n'existe pas.
     */
    /**
     * Champ du formulaire d'ajout (corps de requête, pas une URL) : la vue envoie
     * l'ULID public ; l'identifiant interne reste accepté. 404 sinon.
     */
    private function demandeDuFormulaire($valeur)
    {
        $valeur = (string) $valeur;

        if (\Illuminate\Support\Str::isUlid($valeur)) {
            return Demande::where('ulid', strtolower($valeur))->value('id') ?? abort(404);
        }

        return ctype_digit($valeur) ? (int) $valeur : abort(404);
    }

    /**
     * E2 (M-01, A-31 : règle N01 conservée et tracée). Après la soumission et
     * tant que le supérieur n'a pas validé, le demandeur peut encore modifier
     * ses lignes : chaque ajout, modification ou retrait est alors journalisé
     * (ancienne et nouvelle valeur), pour que le supérieur voie ce qui a
     * changé. En préparation, rien n'est journalisé (brouillon).
     */
    private function tracerSiSoumise(Demande $demande, string $operation, ?Article $article, ?array $avant, ?int $quantite): void
    {
        if ($demande->statut === 'En préparation') {
            return;
        }

        app(\App\Demandes\JournalDemandes::class)->consigner($demande, \App\Demandes\JournalDemandes::MODIFICATION_LIGNES, $demande->statut, null, [
            'operation' => $operation,
            'avant' => $avant,
            'apres' => $article === null ? null : ['article' => $article->libelle, 'article_id' => (int) $article->id, 'quantite' => $quantite],
        ]);
    }

    private function demandeVerrouillee($demandeId): Demande
    {
        return Demande::whereKey($demandeId)
            ->lockForUpdate()
            ->firstOrFail();
    }

    /**
     * Demande à laquelle appartient la ligne (404 si la ligne n'existe pas).
     * Lecture faite AVANT la transaction : une lecture simple dans la
     * transaction fixerait sa vue des données avant la pose du verrou.
     */
    private function demandeDeLaLigne($id)
    {
        // Lot 3 (D13) : la ligne est désignée par son ULID public.
        $demandeId = $this->trouverParIdentifiantPublic(ArticleDemande::class, $id)->demande_id;

        if ($demandeId === null) {
            abort(404);
        }

        return $demandeId;
    }

    /**
     * Relit la ligne SOUS le verrou de sa demande, par une lecture
     * verrouillante (dernière version validée) : elle a pu être supprimée
     * entre-temps. 404 sinon.
     */
    private function ligneVerrouillee($id, Demande $demande): ArticleDemande
    {
        return ArticleDemande::where('ulid', strtolower((string) $id))
            ->where('demande_id', $demande->id)
            ->lockForUpdate()
            ->firstOrFail();
    }

    /**
     * Règle de l'interface (demandes/show.blade.php), appliquée côté serveur :
     * seul le propriétaire agit sur les lignes, sans exception, et seulement
     * tant que le supérieur n'a pas validé.
     */
    private function refusSiNonModifiable(Demande $demande)
    {
        if ((int) $demande->user_id !== (int) auth()->id()) {
            abort(403);
        }

        if ($demande->validation_superieur) {
            return back()->with(

                'error',

                'Cette demande ne peut plus être modifiée.'

            );
        }

        return null;
    }


    //Export Excel
    public function exportExcel()
    {
        return Excel::download(
            new ArticleDemandesExport,
            'articles-demandes.xlsx'
        );
    }

    //Export CSV
    public function exportCsv()
    {
        return Excel::download(
            new ArticleDemandesExport,
            'articles-demandes.csv'
        );
    }
}

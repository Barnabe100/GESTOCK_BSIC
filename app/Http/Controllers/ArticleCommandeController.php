<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use App\Models\ArticleCommande;
use App\Models\Commande;
use App\Models\Article;
use App\Exports\ArticleCommandesExport;
use Maatwebsite\Excel\Facades\Excel;



class ArticleCommandeController extends Controller
{
    use Concerns\ResoutIdentifiantsPublics;


    public function store(Request $request)
    {
        // Lot 3 (D13) : le formulaire envoie l'ULID public de la commande ; il est
        // converti en clé interne avant les contrôles existants (inchangés).
        if (\Illuminate\Support\Str::isUlid((string) $request->input('commande_id'))) {
            $request->merge(['commande_id' => Commande::where('ulid', strtolower($request->input('commande_id')))->value('id')]);
        }

        // Quantité et prix contrôlés côté serveur (plus de ligne à −5).
        $request->validate([
            'commande_id' => 'required|integer|exists:commandes,id',
            'article_id' => 'required|integer|exists:articles,id',
            'quantite' => 'required|integer|min:1',
            'prix_unitaire' => 'required|numeric|min:0',
        ], \App\Http\Controllers\ArticleDemandeController::MESSAGES_LIGNE);

        $existe = ArticleCommande::where('commande_id', $request->commande_id)
            ->where('article_id', $request->article_id)
            ->exists();

        if ($existe) {
            return back()
                ->withInput()
                ->with('error', 'Cet article est déjà présent dans cette commande.');
        }

        $commande = Commande::with('articles')
            ->findOrFail(
                $request->commande_id
            );

        // Arbitrage métier : un article archivé n'entre jamais dans une
        // nouvelle ligne de commande (un article sans prix enregistré reste
        // accepté : le prix unitaire saisi est obligatoire, règle ci-dessus).
        if (Article::whereKey($request->article_id)->value('archiver')) {
            return back()->withInput()->with('error', \App\Commandes\LignesCommande::MESSAGE_ARTICLE_ARCHIVE);
        }

        // Socle des droits : aucune ligne ajoutée à une commande validée
        // (condition de l'interface), message existant.
        if ($commande->validation) {
            return back()->with('error', 'Commande déjà validée');
        }

        // Q2 : lignes modifiables seulement « En préparation » (pas pendant
        // « Prête pour validation » ; à nouveau après un rejet).
        if (! $commande->estModifiable()) {
            return back()->with('error', \App\Http\Controllers\CommandeController::MESSAGE_NON_MODIFIABLE);
        }

        $montantUtilise =
            $commande->articles->sum(
                function ($item) {
                    return
                        $item->quantite
                        *
                        $item->prix_unitaire;
                }
            );

        $montantNouvelArticle =
            $request->quantite
            *
            $request->prix_unitaire;

        if (
            ($montantUtilise + $montantNouvelArticle)
            >
            $commande->montant
        ) {

            $reste =
                $commande->montant
                -
                $montantUtilise;

            return back()->with(

                'error',

                'Montant dépassé. Reste disponible : '
                    . number_format(
                        $reste,
                        2,
                        ',',
                        ' '
                    )

            );
        }

        ArticleCommande::create([

            'commande_id' =>
            $request->commande_id,

            'article_id' =>
            $request->article_id,

            'quantite' =>
            $request->quantite,

            'prix_unitaire' =>
            $request->prix_unitaire,

            'quantite_livree' => 0,

            'quantite_restante' =>
            $request->quantite

        ]);

        return back()->with(
            'success',
            'Article ajouté'
        );
    }

    public function update(
        Request $request,
        $id
    ) {

        $ligne = $this->trouverParIdentifiantPublic(ArticleCommande::class, $id);

        $commande = $ligne->commande;

        // Aucune modification de quantité ou de prix après la validation
        // (message existant).
        if ($commande->validation) {
            return back()->with('error', 'Commande déjà validée');
        }

        // Q2 : lignes modifiables seulement « En préparation » (pas pendant
        // « Prête pour validation » ; à nouveau après un rejet).
        if (! $commande->estModifiable()) {
            return back()->with('error', \App\Http\Controllers\CommandeController::MESSAGE_NON_MODIFIABLE);
        }

        $request->validate([

            'quantite' => 'required|integer|min:1',

            'prix_unitaire' => 'required|numeric|min:0',

        ]);

        $montantUtilise =
            $commande->articles
            ->where('id', '!=', $ligne->id)
            ->sum(function ($item) {

                return
                    $item->quantite
                    *
                    $item->prix_unitaire;
            });

        $nouveauMontant =
            $request->quantite
            *
            $request->prix_unitaire;

        if (
            ($montantUtilise + $nouveauMontant)
            >
            $commande->montant
        ) {

            $reste =
                $commande->montant
                -
                $montantUtilise;

            return back()->with(

                'error',

                'Montant dépassé. Disponible : '
                    . number_format(
                        $reste,
                        2,
                        ',',
                        ' '
                    )

            );
        }

        $ligne->update([

            'quantite' =>
            $request->quantite,

            'prix_unitaire' =>
            $request->prix_unitaire,

            'quantite_restante' =>
            $request->quantite
                -
                $ligne->quantite_livree

        ]);

        return back()->with(

            'success',

            'Ligne modifiée avec succès'

        );
    }

    public function destroy($id)
    {
        $ligne = $this->trouverParIdentifiantPublic(ArticleCommande::class, $id);

        // Socle des droits : aucune ligne supprimée d'une commande validée
        // (condition de l'interface), message existant.
        if ($ligne->commande && $ligne->commande->validation) {
            return back()->with('error', 'Commande déjà validée');
        }

        // Q2 : lignes modifiables seulement « En préparation » (pas pendant
        // « Prête pour validation » ; à nouveau après un rejet).
        if ($ligne->commande && ! $ligne->commande->estModifiable()) {
            return back()->with('error', \App\Http\Controllers\CommandeController::MESSAGE_NON_MODIFIABLE);
        }

        $ligne->delete();

        return back()->with(
            'success',
            'Article supprimé'
        );
    }




    //Export Excel
    public function exportExcel()
    {
        // Arbitrage A : sans l'accès complet au module, export limité aux
        // commandes entièrement réceptionnées (filtre côté serveur).
        return Excel::download(
            new ArticleCommandesExport(utilisateur: auth()->user()),
            'articles-commandes.xlsx'
        );
    }

    //Export CSV
    public function exportCsv()
    {
        // Arbitrage A : sans l'accès complet au module, export limité aux
        // commandes entièrement réceptionnées (filtre côté serveur).
        return Excel::download(
            new ArticleCommandesExport(utilisateur: auth()->user()),
            'articles-commandes.csv'
        );
    }
}

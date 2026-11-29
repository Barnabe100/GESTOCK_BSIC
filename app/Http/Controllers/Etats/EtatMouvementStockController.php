<?php

namespace App\Http\Controllers\Etats;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use App\Models\MouvementStock;
use Maatwebsite\Excel\Facades\Excel;
use App\Models\Article;
use Barryvdh\DomPDF\Facade\Pdf;
use App\Exports\Etats\EtatEntreeStockExport;
use App\Exports\Etats\EtatSortieStockExport;
use App\Exports\Etats\EtatStockFinalExport;
use Carbon\Carbon;

class EtatMouvementStockController extends Controller
{
    use GenereEtats;

    private function getEtatEntrees(
        $dateDebut,
        $dateFin
    ) {

        $resultats = [];

        $mouvements =

            MouvementStock::with(
                'article'
            )

            ->where(
                'type',
                'ENTREE'
            )

            ->whereBetween(
                'date_mouvement',
                [
                    $dateDebut,
                    $dateFin
                ]
            )

            ->orderBy(
                'date_mouvement'
            )

            ->get();


        foreach (
            $mouvements
            as
            $mouvement
        ) {

            // $pu =

            //     $mouvement
            //     ->article
            //     ->prix_unitaire;

            $pu = $mouvement->prix_unitaire;

            if ($pu === null) {
                continue;
            }

            $resultats[] = [

                'date' =>

                $mouvement
                    ->date_mouvement,

                'article' =>

                $mouvement
                    ->article
                    ->libelle,

                'quantite' =>

                $mouvement->quantite,

                'valeur' => $mouvement->quantite * $mouvement->prix_unitaire

            ];
        }

        return $resultats;
    }

    public function exportExcelEntrees(Request $request)
    {
        $c = $this->criteresEtat($request, 'entrees');

        return $this->produireEtat($request, 'entrees',
            fn () => $this->getEtatEntrees($c['date_debut'], $c['date_fin']),
            fn ($data) => Excel::download(
                new EtatEntreeStockExport($data, $c['date_debut'], $c['date_fin']),
                'etat_entrees_stock_' . Carbon::now()->format('Ymd_His') . '.xlsx'
            )
        );
    }

    public function exportPdfEntrees(Request $request)
    {
        $c = $this->criteresEtat($request, 'entrees');

        return $this->produireEtat($request, 'entrees',
            fn () => $this->getEtatEntrees($c['date_debut'], $c['date_fin']),
            fn ($data) => $this->pdfEtat('etats.stocks.entrees_stock', [
                'data' => $data,
                'dateDebut' => $c['date_debut'],
                'dateFin' => $c['date_fin'],
            ], 'etat_entrees_stock')
        );
    }

    //Etat des sorties
    private function getEtatSorties(
        $dateDebut,
        $dateFin,
        $articleId = null
    ) {

        $resultats = [];

        $query = MouvementStock::with(
            'article'
        )

            ->whereIn(
                'type',
                [
                    'SORTIE',
                    'REBUT'
                ]
            )

            ->whereBetween(
                'date_mouvement',
                [
                    $dateDebut,
                    $dateFin
                ]
            );

        /*
    Filtre article optionnel
    */

        if (!empty($articleId)) {

            $query->where(
                'article_id',
                $articleId
            );
        }

        $mouvements = $query

            ->orderBy(
                'date_mouvement'
            )

            ->get();

        foreach (
            $mouvements
            as
            $mouvement
        ) {

            if (
                !$mouvement->article
                ||
                $mouvement->article->cmp === null
            ) {
                continue;
            }

            $resultats[] = [

                'date' =>

                $mouvement->date_mouvement,

                'article' =>

                $mouvement->article->libelle,

                'quantite' =>

                $mouvement->quantite,

                'cmp' =>

                $mouvement->article->cmp,

                'valeur' =>

                $mouvement->quantite
                    *
                    $mouvement->article->cmp

            ];
        }
        return $resultats;
    }


    public function exportExcelSorties(Request $request)
    {
        $c = $this->criteresEtat($request, 'sorties', ['article_id' => 'nullable|integer|exists:articles,id']);

        return $this->produireEtat($request, 'sorties',
            fn () => $this->getEtatSorties($c['date_debut'], $c['date_fin'], $c['article_id'] ?? null),
            fn ($data) => Excel::download(
                new EtatSortieStockExport($data, $c['date_debut'], $c['date_fin']),
                'etat_sorties_stock_' . Carbon::now()->format('Ymd_His') . '.xlsx'
            )
        );
    }

    public function exportPdfSorties(Request $request)
    {
        $c = $this->criteresEtat($request, 'sorties', ['article_id' => 'nullable|integer|exists:articles,id']);

        return $this->produireEtat($request, 'sorties',
            fn () => $this->getEtatSorties($c['date_debut'], $c['date_fin'], $c['article_id'] ?? null),
            fn ($data) => $this->pdfEtat('etats.stocks.sorties_stock', [
                'data' => $data,
                'dateDebut' => $c['date_debut'],
                'dateFin' => $c['date_fin'],
            ], 'etat_sorties_stock')
        );
    }



    //Etat stock Final
    private function getEtatStockFinal(
        $dateDebut,
        $dateFin
    ) {

        $articles = Article::all();

        $resultats = [];

        foreach (
            $articles as $article
        ) {

            // Stock initial compté seulement s'il existait à la date de référence
            $stock = $this->stockInitialPertinent($article, $dateFin);

            $mouvements =

                MouvementStock::where(
                    'article_id',
                    $article->id
                )

                ->where(
                    'date_mouvement',
                    '<=',
                    $dateFin
                )

                ->get();

            foreach (
                $mouvements
                as
                $mouvement
            ) {

                if (
                    $mouvement->type
                    ==
                    'ENTREE'
                ) {

                    $stock +=
                        $mouvement->quantite;
                }

                if (
                    in_array(
                        $mouvement->type,
                        [
                            'SORTIE',
                            'REBUT'
                        ]
                    )
                ) {

                    $stock -=
                        $mouvement->quantite;
                }
            }

            if (
                $article->prix_unitaire === null
                &&
                $stock == 0
            ) {
                continue;
            }

            $resultats[] = [

                'date' =>
                $dateFin,

                'article' =>
                $article->libelle,

                'quantite' =>
                $stock,

                // 'valeur' =>
                // $stock
                //     *
                //     $article->prix_unitaire

                'cmp' =>
                $article->cmp,

                'valeur' =>
                $stock * $article->cmp

            ];
        }

        return $resultats;
    }

    public function exportExcelStockFinal(Request $request)
    {
        $c = $this->criteresEtat($request, 'stock_final');

        return $this->produireEtat($request, 'stock_final',
            fn () => $this->getEtatStockFinal($c['date_debut'], $c['date_fin']),
            fn ($data) => Excel::download(
                new EtatStockFinalExport($data, $c['date_debut'], $c['date_fin']),
                'etat_stock_final_' . Carbon::now()->format('Ymd_His') . '.xlsx'
            ),
            fn ($data) => collect($data)->every(fn ($l) => (float) $l['quantite'] == 0)
        );
    }

    public function exportPdfStockFinal(Request $request)
    {
        $c = $this->criteresEtat($request, 'stock_final');

        return $this->produireEtat($request, 'stock_final',
            fn () => $this->getEtatStockFinal($c['date_debut'], $c['date_fin']),
            fn ($data) => $this->pdfEtat('etats.stocks.stock_final', [
                'data' => $data,
                'dateDebut' => $c['date_debut'],
                'dateFin' => $c['date_fin'],
            ], 'etat_stock_final'),
            fn ($data) => collect($data)->every(fn ($l) => (float) $l['quantite'] == 0)
        );
    }
}

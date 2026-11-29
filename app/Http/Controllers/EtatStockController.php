<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use App\Models\MouvementStock;
use App\Exports\Etats\EtatStockExport;
use Maatwebsite\Excel\Facades\Excel;
use App\Models\Article;
use Barryvdh\DomPDF\Facade\Pdf;
use App\Exports\Etats\EtatStockValoriseExport;
use Carbon\Carbon;
use App\Http\Controllers\Etats\GenereEtats;

class EtatStockController extends Controller
{
    use GenereEtats;

    public function index()
    {

        return view(
            'etats.stocks.index'
        );
    }
    private function getEtatStock(
        $dateDebut,
        $dateFin
    ) {

        $articles = Article::all();
        $resultats = [];
        foreach (
            $articles
            as
            $article
        ) {

            $dernierMouvement = MouvementStock::where(
                'article_id',
                $article->id
            )
                ->whereBetween(
                    'date_mouvement',
                    [
                        $dateDebut,
                        $dateFin
                    ]
                )
                ->orderByDesc(
                    'date_mouvement'
                )
                ->first();


            //Stock début période (stock initial compté seulement s'il existait dans la période)
            $stockDebut = $this->stockInitialPertinent($article, $dateFin);
            $mouvementsAvant =
                MouvementStock::where(
                    'article_id',
                    $article->id
                )
                ->where(
                    'date_mouvement',
                    '<',
                    $dateDebut
                )->get();

            foreach (
                $mouvementsAvant
                as
                $mouvement
            ) {

                if (
                    $mouvement->type
                    ==
                    'ENTREE'
                ) {
                    $stockDebut +=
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
                    $stockDebut -= $mouvement->quantite;
                }
            }
            //Entrées période

            $entrees =

                MouvementStock::where(
                    'article_id',
                    $article->id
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

                ->sum(
                    'quantite'
                );



            /*
            Sorties période
            */

            $sorties =

                MouvementStock::where(
                    'article_id',
                    $article->id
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
                )

                ->sum(
                    'quantite'
                );



            /*
            Stock fin période
            */

            $stockFin = $stockDebut + $entrees - $sorties;
            $resultats[] = [
                //'date' => date_mouvement,
                // 'date' => $dernierMouvement
                //     ? $dernierMouvement->date_mouvement
                //     : null,
                'article' => $article->libelle,
                'stock_debut' => $stockDebut,
                'entrees' => $entrees,
                'sorties' => $sorties,
                'stock_fin' => $stockFin
            ];

            if (
                $stockDebut == 0
                &&
                $entrees == 0
                &&
                $sorties == 0
                &&
                $stockFin == 0
            ) {
                continue;
            }
        }

        return $resultats;
    }


    public function exportExcel(Request $request)
    {
        $c = $this->criteresEtat($request, 'stock_quantite');

        return $this->produireEtat($request, 'stock_quantite',
            fn () => $this->getEtatStock($c['date_debut'], $c['date_fin']),
            fn ($data) => Excel::download(
                new EtatStockExport($data, $c['date_debut'], $c['date_fin']),
                'etat_stock_' . Carbon::now()->format('Ymd_His') . '.xlsx'
            ),
            fn ($data) => collect($data)->every(fn ($l) => (float) $l['stock_debut'] == 0 && (float) $l['entrees'] == 0 && (float) $l['sorties'] == 0 && (float) $l['stock_fin'] == 0)
        );
    }


    public function exportPdf(Request $request)
    {
        $c = $this->criteresEtat($request, 'stock_quantite');

        return $this->produireEtat($request, 'stock_quantite',
            fn () => $this->getEtatStock($c['date_debut'], $c['date_fin']),
            fn ($data) => $this->pdfEtat('etats.stocks.etat_periode', [
                'data' => $data,
                'dateDebut' => $c['date_debut'],
                'dateFin' => $c['date_fin'],
            ], 'etat_stock'),
            fn ($data) => collect($data)->every(fn ($l) => (float) $l['stock_debut'] == 0 && (float) $l['entrees'] == 0 && (float) $l['sorties'] == 0 && (float) $l['stock_fin'] == 0)
        );
    }


    //Etat avec valeur
    private function getEtatStockValorise(
        $dateDebut,
        $dateFin
    ) {
        $articles = Article::all();

        $resultats = [];

        foreach (
            $articles as $article
        ) {

            // Stock initial compté seulement s'il existait dans la période
            $stockDebut =
                $this->stockInitialPertinent($article, $dateFin);

            $mouvementsAvant =
                MouvementStock::where(
                    'article_id',
                    $article->id
                )
                ->where(
                    'date_mouvement',
                    '<',
                    $dateDebut
                )
                ->get();

            foreach (
                $mouvementsAvant
                as
                $mouvement
            ) {

                if (
                    $mouvement->type
                    == 'ENTREE'
                ) {

                    $stockDebut +=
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

                    $stockDebut -=
                        $mouvement->quantite;
                }
            }

            $entrees =
                MouvementStock::where(
                    'article_id',
                    $article->id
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
                ->sum(
                    'quantite'
                );

            $entreeValeur = MouvementStock::where(
                'article_id',
                $article->id
            )
                ->where(
                    'type',
                    'ENTREE'
                )
                ->whereBetween(
                    'date_mouvement',
                    [$dateDebut, $dateFin]
                )
                ->get()
                ->sum(function ($mouvement) {

                    return
                        $mouvement->quantite
                        *
                        $mouvement->prix_unitaire;
                });

            $sorties =
                MouvementStock::where(
                    'article_id',
                    $article->id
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
                )
                ->sum(
                    'quantite'
                );

            $stockFin =
                $stockDebut
                + $entrees
                - $sorties;

            // $pu = $article->prix_unitaire;
            $cmp = $article->cmp;

            $resultats[] = [

                //'date' =>$dateFin,

                //'date' => $mouvement->date_mouvement,

                'article' =>
                $article->libelle,

                'cmp' => $cmp,

                'stock_debut_qte' =>
                $stockDebut,

                'stock_debut_valeur' =>
                $stockDebut * $cmp,

                'entree_qte' =>
                $entrees,

                'entree_valeur' => $entreeValeur,

                'sortie_qte' =>
                $sorties,

                'sortie_valeur' =>
                $sorties * $cmp,

                'stock_fin_qte' =>
                $stockFin,

                'stock_fin_valeur' =>
                $stockFin * $cmp,

            ];
            if (
                empty($article->prix_unitaire)
                &&
                $stockDebut == 0
                &&
                $entrees == 0
                &&
                $sorties == 0
                &&
                $stockFin == 0
            ) {
                continue;
            }
        }

        return $resultats;
    }

    public function exportExcelValorise(Request $request)
    {
        $c = $this->criteresEtat($request, 'stock_valorise');

        return $this->produireEtat($request, 'stock_valorise',
            fn () => $this->getEtatStockValorise($c['date_debut'], $c['date_fin']),
            fn ($data) => Excel::download(
                new EtatStockValoriseExport($data, $c['date_debut'], $c['date_fin']),
                'etat_stock_valorise_' . Carbon::now()->format('Ymd_His') . '.xlsx'
            ),
            fn ($data) => collect($data)->every(fn ($l) => (float) $l['stock_debut_qte'] == 0 && (float) $l['entree_qte'] == 0 && (float) $l['sortie_qte'] == 0 && (float) $l['stock_fin_qte'] == 0)
        );
    }

    public function exportPdfValorise(Request $request)
    {
        $c = $this->criteresEtat($request, 'stock_valorise');

        return $this->produireEtat($request, 'stock_valorise',
            fn () => $this->getEtatStockValorise($c['date_debut'], $c['date_fin']),
            fn ($data) => $this->pdfEtat('etats.stocks.etat_valorise', [
                'data' => $data,
                'dateDebut' => $c['date_debut'],
                'dateFin' => $c['date_fin'],
            ], 'etat_stock_valorise'),
            fn ($data) => collect($data)->every(fn ($l) => (float) $l['stock_debut_qte'] == 0 && (float) $l['entree_qte'] == 0 && (float) $l['sortie_qte'] == 0 && (float) $l['stock_fin_qte'] == 0)
        );
    }
}

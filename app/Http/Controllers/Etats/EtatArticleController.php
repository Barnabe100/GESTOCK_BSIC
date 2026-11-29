<?php

namespace App\Http\Controllers\Etats;

use App\Http\Controllers\Controller;

use App\Models\Article;

use Barryvdh\DomPDF\Facade\Pdf;

use Maatwebsite\Excel\Facades\Excel;

use App\Exports\Etats\StockParArticleExport;
use Carbon\Carbon;
use Illuminate\Http\Request;

class EtatArticleController extends Controller
{
    use GenereEtats;

    /*
    |--------------------------------------------------------------------------
    | STOCK PAR ARTICLE
    |--------------------------------------------------------------------------
    */

    // 🔥 EXCEL
    public function stockParArticleExcel()
    {
        return Excel::download(
            new StockParArticleExport,
            'stock_par_article_' . Carbon::now()->format('Ymd_His') . '.xlsx'
        );
    }

    // 🔥 PDF
    public function stockParArticlePdf(Request $request)
    {
        // Hors menu (menu « articles » en commentaire). Requête métier inchangée.
        return $this->produireEtat($request, '',
            fn () => Article::with([
                'categorie'
            ])
                ->where('archiver', 0)
                ->get(),
            fn ($articles) => $this->pdfEtat('etats.articles.stock_par_article', compact('articles'), 'stock_par_article')
        );
    }
}

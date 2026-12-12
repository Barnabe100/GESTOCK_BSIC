<?php

namespace App\Http\Controllers\Etats;

use App\Etats\EtatsArticles;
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
    public function stockParArticleExcel(Request $request)
    {
        // Gestion d'erreur commune des états (journalisation, message standard) ;
        // téléchargement inchangé, même sans article (comportement existant).
        return $this->produireEtat($request, '',
            fn () => true,
            fn () => Excel::download(
                new StockParArticleExport,
                'stock_par_article_' . Carbon::now()->format('Ymd_His') . '.xlsx'
            ),
            fn () => false
        );
    }

    // 🔥 PDF
    public function stockParArticlePdf(Request $request)
    {
        // Hors menu (menu « articles » en commentaire). Périmètre inchangé ; tri par catégorie puis intitulé.
        return $this->produireEtat($request, '',
            fn () => EtatsArticles::stockParArticle(),
            fn ($articles) => $this->pdfEtat('etats.articles.stock_par_article', compact('articles'), 'stock_par_article')
        );
    }
}

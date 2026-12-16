<?php

namespace App\Http\Controllers\Etats;

use App\Etats\EtatsStock;
use App\Exports\Etats\EtatAjustementsInventaireExport;
use App\Exports\Etats\EtatEntreeStockExport;
use App\Exports\Etats\EtatSortieStockExport;
use App\Exports\Etats\EtatStockFinalExport;
use App\Http\Controllers\Controller;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Maatwebsite\Excel\Facades\Excel;

/**
 * États des entrées, des sorties et du stock final. Les données (quantités,
 * CMUP daté, valeurs, classement) viennent de App\Etats\EtatsStock, communes
 * au PDF et à l'Excel.
 */
class EtatMouvementStockController extends Controller
{
    use GenereEtats;

    /**
     * Entrées de la période, valorisées à leur prix d'entrée. Une entrée sans
     * prix est conservée (quantité exacte) avec une valeur non déterminable.
     */
    private function getEtatEntrees($dateDebut, $dateFin)
    {
        return (new EtatsStock($dateDebut, $dateFin))->entrees();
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

    /**
     * C-B : ajustements d'inventaire de la période (surplus et manques), au
     * CMUP appliqué par la valorisation ; totaux séparés.
     */
    private function getEtatAjustements($dateDebut, $dateFin)
    {
        return (new EtatsStock($dateDebut, $dateFin))->ajustements();
    }

    public function exportExcelAjustements(Request $request)
    {
        $c = $this->criteresEtat($request, 'ajustements');

        return $this->produireEtat($request, 'ajustements',
            fn () => $this->getEtatAjustements($c['date_debut'], $c['date_fin']),
            fn ($data) => Excel::download(
                new EtatAjustementsInventaireExport($data, $c['date_debut'], $c['date_fin']),
                'etat_ajustements_inventaire_' . Carbon::now()->format('Ymd_His') . '.xlsx'
            )
        );
    }

    public function exportPdfAjustements(Request $request)
    {
        $c = $this->criteresEtat($request, 'ajustements');

        return $this->produireEtat($request, 'ajustements',
            fn () => $this->getEtatAjustements($c['date_debut'], $c['date_fin']),
            fn ($data) => $this->pdfEtat('etats.stocks.ajustements_inventaire', [
                'data' => $data,
                'dateDebut' => $c['date_debut'],
                'dateFin' => $c['date_fin'],
            ], 'etat_ajustements_inventaire')
        );
    }

    /** Sorties et rebuts de la période, au CMUP applicable à chaque mouvement. */
    private function getEtatSorties($dateDebut, $dateFin, $articleId = null)
    {
        return $this->etatSorties($dateDebut, $dateFin, $articleId)['lignes'];
    }

    private function etatSorties($dateDebut, $dateFin, $articleId = null): array
    {
        $etats = new EtatsStock($dateDebut, $dateFin);
        $lignes = $etats->sorties(empty($articleId) ? null : (int) $articleId);

        return ['lignes' => $lignes, 'lacunes' => $etats->lacunes($lignes)];
    }

    public function exportExcelSorties(Request $request)
    {
        $c = $this->criteresEtat($request, 'sorties', ['article_id' => 'nullable|integer|exists:articles,id']);

        return $this->produireEtat($request, 'sorties',
            fn () => $this->etatSorties($c['date_debut'], $c['date_fin'], $c['article_id'] ?? null),
            fn ($etat) => Excel::download(
                new EtatSortieStockExport($etat['lignes'], $c['date_debut'], $c['date_fin'], $etat['lacunes']),
                'etat_sorties_stock_' . Carbon::now()->format('Ymd_His') . '.xlsx'
            ),
            fn ($etat) => count($etat['lignes']) === 0
        );
    }

    public function exportPdfSorties(Request $request)
    {
        $c = $this->criteresEtat($request, 'sorties', ['article_id' => 'nullable|integer|exists:articles,id']);

        return $this->produireEtat($request, 'sorties',
            fn () => $this->etatSorties($c['date_debut'], $c['date_fin'], $c['article_id'] ?? null),
            fn ($etat) => $this->pdfEtat('etats.stocks.sorties_stock', [
                'data' => $etat['lignes'],
                'lacunes' => $etat['lacunes'],
                'dateDebut' => $c['date_debut'],
                'dateFin' => $c['date_fin'],
            ], 'etat_sorties_stock'),
            fn ($etat) => count($etat['lignes']) === 0
        );
    }

    /**
     * Stock final : quantité disponible à la date de fin, CMUP applicable à
     * cette date, valeur = quantité × CMUP.
     */
    private function getEtatStockFinal($dateDebut, $dateFin)
    {
        return $this->etatStockFinal($dateDebut, $dateFin)['lignes'];
    }

    private function etatStockFinal($dateDebut, $dateFin): array
    {
        $etats = new EtatsStock($dateDebut, $dateFin);
        $lignes = $etats->final();

        return ['lignes' => $lignes, 'lacunes' => $etats->lacunes($lignes)];
    }

    private static function stockFinalVide(array $etat): bool
    {
        return collect($etat['lignes'])->every(fn ($l) => (float) $l['quantite'] == 0);
    }

    public function exportExcelStockFinal(Request $request)
    {
        $c = $this->criteresEtat($request, 'stock_final');

        return $this->produireEtat($request, 'stock_final',
            fn () => $this->etatStockFinal($c['date_debut'], $c['date_fin']),
            fn ($etat) => Excel::download(
                new EtatStockFinalExport($etat['lignes'], $c['date_debut'], $c['date_fin'], $etat['lacunes']),
                'etat_stock_final_' . Carbon::now()->format('Ymd_His') . '.xlsx'
            ),
            fn ($etat) => self::stockFinalVide($etat)
        );
    }

    public function exportPdfStockFinal(Request $request)
    {
        $c = $this->criteresEtat($request, 'stock_final');

        return $this->produireEtat($request, 'stock_final',
            fn () => $this->etatStockFinal($c['date_debut'], $c['date_fin']),
            fn ($etat) => $this->pdfEtat('etats.stocks.stock_final', [
                'data' => $etat['lignes'],
                'lacunes' => $etat['lacunes'],
                'dateDebut' => $c['date_debut'],
                'dateFin' => $c['date_fin'],
            ], 'etat_stock_final'),
            fn ($etat) => self::stockFinalVide($etat)
        );
    }
}

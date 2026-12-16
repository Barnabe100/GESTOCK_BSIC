<?php

namespace App\Http\Controllers;

use App\Etats\EtatsStock;
use App\Exports\Etats\EtatStockExport;
use App\Exports\Etats\EtatStockValoriseExport;
use App\Http\Controllers\Etats\GenereEtats;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Maatwebsite\Excel\Facades\Excel;

class EtatStockController extends Controller
{
    use GenereEtats;

    public function index()
    {
        return view('etats.stocks.index');
    }

    /**
     * État des stocks en quantité (calcul commun PDF/Excel : App\Etats\EtatsStock).
     * Lignes triées par catégorie puis par article.
     */
    private function getEtatStock($dateDebut, $dateFin)
    {
        return (new EtatsStock($dateDebut, $dateFin))->quantite();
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
            fn ($data) => self::quantiteVide($data)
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
            fn ($data) => self::quantiteVide($data)
        );
    }

    /**
     * État valorisé : quantités et valeurs au CMUP daté (début : veille de la
     * période ; fin : date de fin ; sorties : CMUP applicable à chaque sortie ;
     * entrées : prix d'entrée).
     */
    private function getEtatStockValorise($dateDebut, $dateFin)
    {
        return $this->etatValorise($dateDebut, $dateFin)['lignes'];
    }

    /** Lignes et limites des données (CMUP non déterminable) de l'état valorisé. */
    private function etatValorise($dateDebut, $dateFin): array
    {
        $etats = new EtatsStock($dateDebut, $dateFin);
        $lignes = $etats->valorise();

        return ['lignes' => $lignes, 'lacunes' => $etats->lacunes($lignes)];
    }

    /** État vide : aucune quantité, ajustements d'inventaire compris (C-B). */
    private static function quantiteVide(array $data): bool
    {
        return collect($data)->every(fn ($l) => (float) $l['stock_debut'] == 0 && (float) $l['entrees'] == 0 && (float) $l['sorties'] == 0
            && (float) $l['ajust_plus'] == 0 && (float) $l['ajust_moins'] == 0 && (float) $l['stock_fin'] == 0);
    }

    private static function valoriseVide(array $etat): bool
    {
        return collect($etat['lignes'])->every(fn ($l) => (float) $l['stock_debut_qte'] == 0 && (float) $l['entree_qte'] == 0 && (float) $l['sortie_qte'] == 0
            && (float) $l['ajust_plus_qte'] == 0 && (float) $l['ajust_moins_qte'] == 0 && (float) $l['stock_fin_qte'] == 0);
    }

    public function exportExcelValorise(Request $request)
    {
        $c = $this->criteresEtat($request, 'stock_valorise');

        return $this->produireEtat($request, 'stock_valorise',
            fn () => $this->etatValorise($c['date_debut'], $c['date_fin']),
            fn ($etat) => Excel::download(
                new EtatStockValoriseExport($etat['lignes'], $c['date_debut'], $c['date_fin'], $etat['lacunes']),
                'etat_stock_valorise_' . Carbon::now()->format('Ymd_His') . '.xlsx'
            ),
            fn ($etat) => self::valoriseVide($etat)
        );
    }

    public function exportPdfValorise(Request $request)
    {
        $c = $this->criteresEtat($request, 'stock_valorise');

        return $this->produireEtat($request, 'stock_valorise',
            fn () => $this->etatValorise($c['date_debut'], $c['date_fin']),
            fn ($etat) => $this->pdfEtat('etats.stocks.etat_valorise', [
                'data' => $etat['lignes'],
                'lacunes' => $etat['lacunes'],
                'dateDebut' => $c['date_debut'],
                'dateFin' => $c['date_fin'],
            ], 'etat_stock_valorise'),
            fn ($etat) => self::valoriseVide($etat)
        );
    }
}

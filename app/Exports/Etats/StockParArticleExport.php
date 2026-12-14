<?php

namespace App\Exports\Etats;

use App\Etats\EtatsArticles;
use Maatwebsite\Excel\Concerns\FromCollection;
use Maatwebsite\Excel\Concerns\WithStrictNullComparison;
use Maatwebsite\Excel\Concerns\WithCustomStartCell;
use Maatwebsite\Excel\Concerns\WithHeadings;
use Maatwebsite\Excel\Concerns\WithStyles;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;

/** État du stock par article (Excel) : mêmes articles, ordre et colonnes que le PDF. */
class StockParArticleExport implements FromCollection, WithStrictNullComparison, WithHeadings, WithStyles, WithCustomStartCell
{
    public function collection()
    {
        return EtatsArticles::stockParArticle()->map(fn ($article) => [
            'code' => $article->code,
            // La désignation d'un article est son libellé (aucune colonne « designation »).
            'designation' => $article->libelle,
            'categorie' => $article->categorie->libelle ?? '',
            'stock_disponible' => $article->stock_disponible,
            'stock_securite' => $article->stock_securite,
            'etat_stock' => EtatsArticles::etatStock($article),
        ]);
    }

    public function headings(): array
    {
        return [
            'Code',
            'Désignation',
            'Catégorie',
            'Stock disponible',
            'Stock sécurité',
            'État stock',
        ];
    }

    public function startCell(): string
    {
        return 'A5';
    }

    public function styles(Worksheet $sheet)
    {
        $f = new FeuilleEtat($sheet, 6);
        $f->titre('ÉTAT DU STOCK PAR ARTICLE');
        $f->styleEntete('A5:F5');
        $derniere = $sheet->getHighestRow();
        $f->bordures(5, $derniere);
        $f->filtre(5, $derniere);
        $f->retourALaLigne(['B', 'C'], 6, $derniere);
        $f->largeurs([14, 36, 28, 16, 16, 14]);
        // Lot F : quantités au format des états (0 affiché, comparaison stricte).
        if ($derniere >= 6) {
            $sheet->getStyle('D6:E'.$derniere)->getNumberFormat()->setFormatCode(FeuilleEtat::FORMAT_QUANTITE);
        }
    }
}

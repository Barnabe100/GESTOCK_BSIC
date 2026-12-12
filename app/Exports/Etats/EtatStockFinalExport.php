<?php

namespace App\Exports\Etats;

use App\Etats\FormatEtat;
use App\Etats\Presentation;
use Maatwebsite\Excel\Concerns\FromArray;
use Maatwebsite\Excel\Concerns\WithStyles;
use Maatwebsite\Excel\Concerns\WithTitle;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;

/**
 * État de stock final (Excel) : mêmes données, colonnes, classement et totaux
 * que le PDF (DATE | INTITULÉ | QUANTITÉ | CMUP | VALEUR, par catégorie).
 */
class EtatStockFinalExport implements FromArray, WithStyles, WithTitle
{
    public function __construct(
        protected array $data,
        protected $dateDebut,
        protected $dateFin,
        protected array $lacunes = []
    ) {
    }

    public function array(): array
    {
        return [];
    }

    public function title(): string
    {
        return 'Stock Final';
    }

    public function styles(Worksheet $sheet)
    {
        $f = new FeuilleEtat($sheet, 5);
        $f->titre('ÉTAT DE STOCK FINAL', FormatEtat::periode($this->dateDebut, $this->dateFin));

        $sheet->mergeCells('A5:A6');
        $sheet->mergeCells('B5:B6');
        $sheet->mergeCells('C5:E5');
        $f->entetes(5, ['DATE', 'INTITULÉ', 'STOCK EN FIN DE PÉRIODE', null, null]);
        $f->entetes(6, [null, null, 'QUANTITÉ', 'CMUP', 'VALEUR']);

        $etat = Presentation::parCategorie($this->data, ['valeur']);
        if (count($this->data) === 0) {
            $f->aucuneDonnee(7);
            $derniere = 7;
        } else {
            $derniere = $f->parCategorie(7, $etat, function (int $l, array $d) use ($f) {
                $f->date('A'.$l, $d['date']);
                $f->texte('B'.$l, $d['article']);
                $f->quantite('C'.$l, $d['quantite']);
                $f->cmup('D'.$l, $d['cmp']);
                $f->montant('E'.$l, $d['valeur']);
            }, [5 => 'valeur']);
        }

        $f->bordures(5, $derniere);
        if (count($this->data) > 0) {
            $f->filtre(6, $derniere);
            $f->retourALaLigne(['B'], 7, $derniere);
        }
        $f->notes($derniere + 1, $this->lacunes, $etat['totaux']['valeur']['partiel']);
        $f->largeurs([14, 40, 14, 16, 18]);
    }
}

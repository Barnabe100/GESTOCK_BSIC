<?php

namespace App\Exports\Etats;

use App\Etats\FormatEtat;
use App\Etats\Presentation;
use Maatwebsite\Excel\Concerns\FromArray;
use Maatwebsite\Excel\Concerns\WithStyles;
use Maatwebsite\Excel\Concerns\WithTitle;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;

/** État des sorties de stock (Excel) : mêmes données, groupes et totaux que le PDF. */
class EtatSortieStockExport implements FromArray, WithStyles, WithTitle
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
        return 'Sorties Stock';
    }

    public function styles(Worksheet $sheet)
    {
        $f = new FeuilleEtat($sheet, 4);
        $f->titre('ÉTAT DES SORTIES DE STOCK', FormatEtat::periode($this->dateDebut, $this->dateFin));

        $sheet->mergeCells('A5:A6');
        $sheet->mergeCells('B5:B6');
        $sheet->mergeCells('C5:D5');
        $f->entetes(5, ['DATE', 'INTITULÉ', 'SORTIE DE LA PÉRIODE', null]);
        $f->entetes(6, [null, null, 'QUANTITÉ', 'VALEUR']);

        $etat = Presentation::parCategorie($this->data, ['valeur'], ['date', 'mouvement_id']);
        if (count($this->data) === 0) {
            $f->aucuneDonnee(7);
            $derniere = 7;
        } else {
            $derniere = $f->parCategorie(7, $etat, function (int $l, array $d) use ($f) {
                $f->date('A'.$l, $d['date']);
                $f->texte('B'.$l, $d['article']);
                $f->quantite('C'.$l, $d['quantite']);
                $f->montant('D'.$l, $d['valeur']);
            }, [4 => 'valeur'], 'article_id');
        }

        $f->bordures(5, $derniere);
        if (count($this->data) > 0) {
            $f->filtre(6, $derniere);
            $f->retourALaLigne(['B'], 7, $derniere);
        }
        $f->notes($derniere + 1, $this->lacunes, $etat['totaux']['valeur']['partiel']);
        $f->largeurs([14, 40, 14, 18]);
    }
}

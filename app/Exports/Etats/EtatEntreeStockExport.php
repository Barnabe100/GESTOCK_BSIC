<?php

namespace App\Exports\Etats;

use App\Etats\FormatEtat;
use App\Etats\Presentation;
use Maatwebsite\Excel\Concerns\FromArray;
use Maatwebsite\Excel\Concerns\WithStyles;
use Maatwebsite\Excel\Concerns\WithTitle;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;

/** État des entrées de stock (Excel) : mêmes données et totaux que le PDF. */
class EtatEntreeStockExport implements FromArray, WithStyles, WithTitle
{
    public function __construct(
        protected array $data,
        protected $dateDebut,
        protected $dateFin
    ) {
    }

    public function array(): array
    {
        return [];
    }

    public function title(): string
    {
        return 'Entrées Stock';
    }

    public function styles(Worksheet $sheet)
    {
        $f = new FeuilleEtat($sheet, 4);
        $f->titre('ÉTAT DES ENTRÉES DE STOCK', FormatEtat::periode($this->dateDebut, $this->dateFin));

        $sheet->mergeCells('A5:A6');
        $sheet->mergeCells('B5:B6');
        $sheet->mergeCells('C5:D5');
        $f->entetes(5, ['DATE', 'INTITULÉ', 'ENTRÉE DE LA PÉRIODE', null]);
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
            }, [4 => 'valeur']);
        }

        $f->bordures(5, $derniere);
        if (count($this->data) > 0) {
            $f->filtre(6, $derniere);
            $f->retourALaLigne(['B'], 7, $derniere);
        }
        $f->notes($derniere + 1, Presentation::lacunes($this->data), $etat['totaux']['valeur']['partiel']);
        $f->largeurs([14, 40, 14, 18]);
    }
}

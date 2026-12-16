<?php

namespace App\Exports\Etats;

use App\Etats\FormatEtat;
use App\Etats\Presentation;
use Maatwebsite\Excel\Concerns\FromArray;
use Maatwebsite\Excel\Concerns\WithStyles;
use Maatwebsite\Excel\Concerns\WithTitle;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;

/** État des stocks en quantité (Excel), regroupé par catégorie comme le PDF ; ajustements d'inventaire en colonnes distinctes (C-B). */
class EtatStockExport implements FromArray, WithStyles, WithTitle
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
        return 'Etat Stock';
    }

    public function styles(Worksheet $sheet)
    {
        $f = new FeuilleEtat($sheet, 7);
        $f->titre('ÉTAT DES STOCKS EN QUANTITÉ', FormatEtat::periode($this->dateDebut, $this->dateFin));
        $f->entetes(5, ['INTITULÉ', 'STOCK EN DÉBUT DE PÉRIODE', 'ENTRÉE DE LA PÉRIODE', 'SORTIE DE LA PÉRIODE', 'AJUSTEMENTS + (SURPLUS)', 'AJUSTEMENTS − (MANQUES)', 'STOCK EN FIN DE PÉRIODE']);

        if (count($this->data) === 0) {
            $f->aucuneDonnee(6);
            $derniere = 6;
        } else {
            $derniere = $f->parCategorie(6, Presentation::parCategorie($this->data), function (int $l, array $d) use ($f) {
                $f->texte('A'.$l, $d['article']);
                $f->quantite('B'.$l, $d['stock_debut']);
                $f->quantite('C'.$l, $d['entrees']);
                $f->quantite('D'.$l, $d['sorties']);
                $f->quantite('E'.$l, $d['ajust_plus']);
                $f->quantite('F'.$l, $d['ajust_moins']);
                $f->quantite('G'.$l, $d['stock_fin']);
            });
        }

        $f->bordures(5, $derniere);
        if (count($this->data) > 0) {
            $f->filtre(5, $derniere);
            $f->retourALaLigne(['A'], 6, $derniere);
        }
        $f->largeurs([36, 15, 15, 15, 15, 15, 15]);
    }
}

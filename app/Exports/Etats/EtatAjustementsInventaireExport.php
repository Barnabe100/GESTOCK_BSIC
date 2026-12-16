<?php

namespace App\Exports\Etats;

use App\Etats\FormatEtat;
use App\Etats\Presentation;
use Maatwebsite\Excel\Concerns\FromArray;
use Maatwebsite\Excel\Concerns\WithStyles;
use Maatwebsite\Excel\Concerns\WithTitle;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;

/**
 * C-B : état des ajustements d'inventaire (Excel) : mêmes données, mêmes
 * colonnes et mêmes totaux (surplus et manques séparés) que le PDF.
 */
class EtatAjustementsInventaireExport implements FromArray, WithStyles, WithTitle
{
    private const TOTAUX = [5 => 'qte_surplus', 6 => 'qte_manque', 8 => 'valeur_surplus', 9 => 'valeur_manque'];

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
        return 'Ajustements inventaire';
    }

    public function styles(Worksheet $sheet)
    {
        $f = new FeuilleEtat($sheet, 10);
        $f->titre('ÉTAT DES AJUSTEMENTS D’INVENTAIRE', FormatEtat::periode($this->dateDebut, $this->dateFin));

        foreach (['A5:A6', 'B5:B6', 'C5:C6', 'D5:D6', 'E5:F5', 'G5:G6', 'H5:I5', 'J5:J6'] as $plage) {
            $sheet->mergeCells($plage);
        }
        $f->entetes(5, ['DATE', 'INVENTAIRE', 'INTITULÉ', 'SENS', 'QUANTITÉ', null, 'CMUP APPLIQUÉ', 'VALEUR', null, 'MOTIF DE L’ÉCART']);
        $f->entetes(6, [null, null, null, null, 'SURPLUS (+)', 'MANQUE (−)', null, 'SURPLUS (+)', 'MANQUE (−)', null]);

        $etat = Presentation::parCategorie($this->data, array_values(self::TOTAUX), ['date', 'mouvement_id']);
        if (count($this->data) === 0) {
            $f->aucuneDonnee(7);
            $derniere = 7;
        } else {
            $derniere = $f->parCategorie(7, $etat, function (int $l, array $d) use ($f) {
                $plus = $d['sens'] === '+';
                $f->date('A'.$l, $d['date']);
                $f->texte('B'.$l, $d['reference']);
                $f->texte('C'.$l, $d['article']);
                $f->texte('D'.$l, $plus ? '+' : '−');
                if ($plus) {
                    $f->quantite('E'.$l, $d['quantite']);
                    $f->montant('H'.$l, $d['valeur']);
                } else {
                    $f->quantite('F'.$l, $d['quantite']);
                    $f->montant('I'.$l, $d['valeur']);
                }
                $f->cmup('G'.$l, $d['cmp']);
                $f->texte('J'.$l, $d['motif']);
            }, self::TOTAUX);
        }

        $partiel = collect($etat['totaux'])->contains(fn ($t) => $t['partiel']);
        $f->bordures(5, $derniere);
        if (count($this->data) > 0) {
            $f->filtre(6, $derniere);
            $f->retourALaLigne(['C', 'J'], 7, $derniere);
        }
        $f->notes($derniere + 1, Presentation::lacunes($this->data), $partiel);
        $f->largeurs([12, 15, 30, 7, 11, 11, 12, 13, 13, 34]);
    }
}

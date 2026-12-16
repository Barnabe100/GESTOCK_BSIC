<?php

namespace App\Exports\Etats;

use App\Etats\FormatEtat;
use App\Etats\Presentation;
use Maatwebsite\Excel\Concerns\FromArray;
use Maatwebsite\Excel\Concerns\WithStyles;
use Maatwebsite\Excel\Concerns\WithTitle;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;

/** État valorisé des stocks (Excel) : mêmes données et totaux que le PDF. */
class EtatStockValoriseExport implements FromArray, WithStyles, WithTitle
{
    private const VALEURS = [3 => 'stock_debut_valeur', 5 => 'entree_valeur', 7 => 'sortie_valeur', 9 => 'ajust_plus_valeur', 11 => 'ajust_moins_valeur', 13 => 'stock_fin_valeur'];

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
        return 'Etat Valorisé';
    }

    public function styles(Worksheet $sheet)
    {
        $f = new FeuilleEtat($sheet, 13);
        $f->titre('ÉTAT VALORISÉ DES STOCKS', FormatEtat::periode($this->dateDebut, $this->dateFin));

        $sheet->mergeCells('A5:A6');
        foreach (['B5:C5', 'D5:E5', 'F5:G5', 'H5:I5', 'J5:K5', 'L5:M5'] as $plage) {
            $sheet->mergeCells($plage);
        }
        $f->entetes(5, ['INTITULÉ', 'STOCK EN DÉBUT DE PÉRIODE', null, 'ENTRÉE DE LA PÉRIODE', null, 'SORTIE DE LA PÉRIODE', null,
            'AJUSTEMENTS + (SURPLUS)', null, 'AJUSTEMENTS − (MANQUES)', null, 'STOCK EN FIN DE PÉRIODE', null]);
        $f->entetes(6, [null, 'QTÉ', 'VALEUR', 'QTÉ', 'VALEUR', 'QTÉ', 'VALEUR', 'QTÉ', 'VALEUR', 'QTÉ', 'VALEUR', 'QTÉ', 'VALEUR']);

        $etat = Presentation::parCategorie($this->data, array_values(self::VALEURS));
        if (count($this->data) === 0) {
            $f->aucuneDonnee(7);
            $derniere = 7;
        } else {
            $derniere = $f->parCategorie(7, $etat, function (int $l, array $d) use ($f) {
                $f->texte('A'.$l, $d['article']);
                $f->quantite('B'.$l, $d['stock_debut_qte']);
                $f->montant('C'.$l, $d['stock_debut_valeur']);
                $f->quantite('D'.$l, $d['entree_qte']);
                $f->montant('E'.$l, $d['entree_valeur']);
                $f->quantite('F'.$l, $d['sortie_qte']);
                $f->montant('G'.$l, $d['sortie_valeur']);
                $f->quantite('H'.$l, $d['ajust_plus_qte']);
                $f->montant('I'.$l, $d['ajust_plus_valeur']);
                $f->quantite('J'.$l, $d['ajust_moins_qte']);
                $f->montant('K'.$l, $d['ajust_moins_valeur']);
                $f->quantite('L'.$l, $d['stock_fin_qte']);
                $f->montant('M'.$l, $d['stock_fin_valeur']);
            }, self::VALEURS);
        }

        $partiel = collect($etat['totaux'])->contains(fn ($t) => $t['partiel']);
        $f->bordures(5, $derniere);
        if (count($this->data) > 0) {
            $f->filtre(6, $derniere);
            $f->retourALaLigne(['A'], 7, $derniere);
        }
        $f->notes($derniere + 1, $this->lacunes, $partiel);
        $f->largeurs([32, 9, 14, 9, 14, 9, 14, 9, 14, 9, 14, 9, 14]);
    }
}

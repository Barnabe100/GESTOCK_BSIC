<?php

namespace App\Exports\Etats;

use App\Models\Demande;
use Maatwebsite\Excel\Concerns\FromCollection;
use Maatwebsite\Excel\Concerns\WithStrictNullComparison;
use Maatwebsite\Excel\Concerns\WithHeadings;
use Maatwebsite\Excel\Concerns\WithCustomStartCell;
use Maatwebsite\Excel\Concerns\WithStyles;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;

class DemandesParServiceExport implements FromCollection, WithStrictNullComparison, WithHeadings, WithStyles, WithCustomStartCell
{
    public function collection()
    {
        return Demande::with([
            'user.service'
        ])
            ->where('archiver', 0)
            ->get()
            ->map(function ($demande) {

                return [

                    // Lot F : même première colonne que le PDF (référence métier).
                    'numero' => $demande->numero,

                    'objet' => $demande->objet,

                    'date' => $demande->date,

                    'utilisateur' => ($demande->user->prenom ?? '')
                        . ' '
                        . ($demande->user->name ?? ''),

                    'service' =>
                    $demande->user->service->nom ?? '',

                    'validation' =>
                    $demande->estDefinitivementValidee()
                        ? 'Validée'
                        : 'Non validée',

                ];
            });
    }

    public function headings(): array
    {
        return [

            'N° demande',
            'Objet',
            'Date',
            'Utilisateur',
            'Service',
            'Validation'

        ];
    }

    /** Titre commun en ligne 3 ; en-têtes en ligne 5 ; données à partir de la ligne 6. */
    public function startCell(): string
    {
        return 'A5';
    }

    /**
     * Titre commun des états, en-têtes en gras, dates converties en vraies
     * dates Excel (jj-mm-aaaa) ; colonnes alignées sur le PDF (lot F : N° demande).
     */
    public function styles(Worksheet $sheet)
    {
        $f = new FeuilleEtat($sheet, 6);
        $f->titre('ÉTAT DES DEMANDES PAR SERVICE');
        $f->styleEntete('A5:F5');
        $derniere = $sheet->getHighestRow();
        $f->datesColonne('C', 6, $derniere);
        $f->bordures(5, $derniere);
        $f->filtre(5, $derniere);
        $f->retourALaLigne(['B', 'D', 'E'], 6, $derniere);
        $f->largeurs([18, 36, 14, 28, 24, 14]);
    }
}

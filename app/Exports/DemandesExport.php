<?php

namespace App\Exports;

use App\Models\Demande;
use App\Support\FormatDate;
use Maatwebsite\Excel\Concerns\FromCollection;
use Maatwebsite\Excel\Concerns\WithStrictNullComparison;
use Maatwebsite\Excel\Concerns\WithColumnFormatting;
use Maatwebsite\Excel\Concerns\WithHeadings;
use Maatwebsite\Excel\Concerns\WithStyles;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;

class DemandesExport implements FromCollection, WithStrictNullComparison, WithHeadings, WithStyles, WithColumnFormatting
{
    public function collection()
    {
        return Demande::with('user')
            ->where('archiver', 0)
            ->get()
            ->map(function ($demande) {

                return [

                    // D16 : référence métier de la demande.
                    'numero' => $demande->numero,

                    'objet' => $demande->objet,

                    'date' => FormatDate::excel($demande->date),

                    'utilisateur' => $demande->user->name ?? '',

                    'validation' => $demande->estDefinitivementValidee()
                        ? 'Validée'
                        : 'En attente',

                    'description' => $demande->description,
                ];
            });
    }

    public function headings(): array
    {
        return [
            'Numéro',
            'Objet',
            'Date',
            'Utilisateur',
            'Validation',
            'Description'
        ];
    }

    public function styles(Worksheet $sheet)
    {
        return [
            1 => [
                'font' => [
                    'bold' => true
                ]
            ],
        ];
    }

    /** A2 : vraies dates Excel (triables et filtrables), affichées jj-mm-aaaa. */
    public function columnFormats(): array
    {
        return ['C' => FormatDate::EXCEL];
    }
}

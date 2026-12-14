<?php

namespace App\Exports;

use App\Models\Categorie;
use Maatwebsite\Excel\Concerns\FromCollection;
use Maatwebsite\Excel\Concerns\WithStrictNullComparison;
use Maatwebsite\Excel\Concerns\WithHeadings;
use Maatwebsite\Excel\Concerns\WithStyles;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;

class CategoriesExport implements FromCollection, WithStrictNullComparison, WithHeadings, WithStyles
{
    /**
    * @return \Illuminate\Support\Collection
    */
    // public function collection()
    // {
    //     //return Categorie::all();
    //     return Categorie::where('archiver', 0)->get();
    // }

    public function collection()
    {
        return Categorie::where('archiver', 0)
        // Lot F : plus de colonne « Code » (les anciens codes restent en base).
        ->select(
            'libelle',
            'description'
        )
        ->get();
    }

    public function headings(): array
    {
        return [
            'Libellé',
            'Description'
        ];
    }

    public function styles(Worksheet $sheet)
    {
        return [
            1 => ['font' => ['bold' => true]],
        ];
    }
}

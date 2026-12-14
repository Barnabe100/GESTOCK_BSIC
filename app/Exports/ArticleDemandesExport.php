<?php

namespace App\Exports;

use App\Models\ArticleDemande;
use App\Support\FormatDate;
use Maatwebsite\Excel\Concerns\FromCollection;
use Maatwebsite\Excel\Concerns\WithStrictNullComparison;
use Maatwebsite\Excel\Concerns\WithColumnFormatting;
use Maatwebsite\Excel\Concerns\WithHeadings;
use Maatwebsite\Excel\Concerns\WithStyles;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;

class ArticleDemandesExport implements FromCollection, WithStrictNullComparison, WithHeadings, WithStyles, WithColumnFormatting
{
    public function collection()
    {
        return ArticleDemande::with([
                'article',
                'demande.user'
            ])
            ->get()
            ->map(function ($ligne) {

                return [

                    // D16 : référence métier de la demande.
                    'numero' => $ligne->demande->numero ?? '',

                    'demande' => $ligne->demande->objet ?? '',

                    'utilisateur' => $ligne->demande->user->name ?? '',

                    'article' => $ligne->article->libelle ?? '',

                    'quantite' => $ligne->quantite,

                    'date_demande' => FormatDate::excel($ligne->demande->date ?? null),
                ];
            });
    }

    public function headings(): array
    {
        return [
            'Numéro',
            'Demande',
            'Utilisateur',
            'Article',
            'Quantité',
            'Date demande'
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
        return ['F' => FormatDate::EXCEL];
    }
}

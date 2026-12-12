<?php

namespace App\Exports;

use App\Models\ArticleCommande;
use App\Support\FormatDate;
use Maatwebsite\Excel\Concerns\FromCollection;
use Maatwebsite\Excel\Concerns\WithColumnFormatting;
use Maatwebsite\Excel\Concerns\WithHeadings;
use Maatwebsite\Excel\Concerns\WithStyles;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;

class ArticleCommandesExport implements FromCollection, WithHeadings, WithStyles, WithColumnFormatting
{
    /**
     * @param  bool  $receptionneesSeulement  Arbitrage A (Consultant) : seules les
     *         lignes des commandes entièrement réceptionnées (livraison = 1).
     */
    public function __construct(private bool $receptionneesSeulement = false, private ?\App\Models\User $utilisateur = null)
    {
    }

    public function collection()
    {
        return ArticleCommande::with([
                'article',
                'commande.fournisseur'
            ])
            ->when($this->receptionneesSeulement, fn ($q) => $q->whereHas('commande', fn ($c) => $c->where('livraison', 1)))
            // C1 : même filtre que la liste (Validateur commande : jamais « En préparation »).
            ->when($this->utilisateur, fn ($q) => $q->whereHas('commande', fn ($c) => $c->visiblesPour($this->utilisateur)))
            ->get()
            ->map(function ($ligne) {

                return [

                    'numero_bc' => $ligne->commande->numero_bon_commande ?? '',

                    'fournisseur' => $ligne->commande->fournisseur->nom ?? '',

                    'article' => $ligne->article->libelle ?? '',

                    'quantite' => $ligne->quantite,

                    'prix' => $ligne->prix,

                    'total' => $ligne->quantite * $ligne->prix,

                    'date_commande' => FormatDate::excel($ligne->commande->date ?? null),
                ];
            });
    }

    public function headings(): array
    {
        return [
            'Numéro BC',
            'Fournisseur',
            'Article',
            'Quantité',
            'Prix',
            'Total',
            'Date commande'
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
        return ['G' => FormatDate::EXCEL];
    }
}

<?php

namespace App\Exports;

use App\Models\ArticleCommande;
use App\Support\FormatDate;
use Maatwebsite\Excel\Concerns\FromCollection;
use Maatwebsite\Excel\Concerns\WithStrictNullComparison;
use Maatwebsite\Excel\Concerns\WithColumnFormatting;
use Maatwebsite\Excel\Concerns\WithHeadings;
use Maatwebsite\Excel\Concerns\WithStyles;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;

class ArticleCommandesExport implements FromCollection, WithStrictNullComparison, WithHeadings, WithStyles, WithColumnFormatting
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

                    // Lot F : la ligne de commande enregistre `prix_unitaire` (l'ancien
                    // `prix`, inexistant, donnait un prix vide et un total nul).
                    'prix' => $ligne->prix_unitaire,

                    'total' => $ligne->quantite * $ligne->prix_unitaire,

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
            'Prix unitaire',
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

    /** A2 et lot F : vraies dates Excel (jj-mm-aaaa) ; quantités, prix unitaires et montants aux formats des états. */
    public function columnFormats(): array
    {
        return [
            'D' => \App\Exports\Etats\FeuilleEtat::FORMAT_QUANTITE,
            'E' => \App\Exports\Etats\FeuilleEtat::FORMAT_CMUP,
            'F' => \App\Exports\Etats\FeuilleEtat::FORMAT_MONTANT,
            'G' => FormatDate::EXCEL,
        ];
    }
}

<?php

namespace App\Exports;

use App\Models\Commande;
use App\Support\FormatDate;
use Maatwebsite\Excel\Concerns\FromCollection;
use Maatwebsite\Excel\Concerns\WithStrictNullComparison;
use Maatwebsite\Excel\Concerns\WithColumnFormatting;
use Maatwebsite\Excel\Concerns\WithHeadings;
use Maatwebsite\Excel\Concerns\WithStyles;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;

class CommandesExport implements FromCollection, WithStrictNullComparison, WithHeadings, WithStyles, WithColumnFormatting
{
    /**
     * @param  bool  $receptionneesSeulement  Arbitrage A (Consultant) : seules les
     *         commandes entièrement réceptionnées (livraison = 1) sont exportées.
     * @param  User|null  $utilisateur  C1 : filtre de visibilité de cet utilisateur.
     */
    public function __construct(private bool $receptionneesSeulement = false, private ?\App\Models\User $utilisateur = null)
    {
    }

    public function collection()
    {
        return Commande::with('fournisseur')
            ->where('archiver', 0)
            ->when($this->receptionneesSeulement, fn ($q) => $q->where('livraison', 1))
            // C1 : même filtre que la liste (Validateur commande : jamais « En préparation »).
            ->when($this->utilisateur, fn ($q) => $q->visiblesPour($this->utilisateur))
            ->get()
            ->map(function ($commande) {

                return [

                    'numero_bc' => $commande->numero_bon_commande,

                    'facture_proforma' => $commande->num_facture_proforma,

                    'date' => FormatDate::excel($commande->date),

                    'fournisseur' => $commande->fournisseur->nom ?? '',

                    'montant' => $commande->montant,

                    'validation' => $commande->validation
                        ? 'Validée'
                        : 'En attente',

                    'livraison' => $commande->livraison
                        ? 'Livrée'
                        : 'Non livrée',

                    'libelle' => $commande->libelle,
                ];
            });
    }

    public function headings(): array
    {
        return [
            'Numéro BC',
            'Facture Proforma',
            'Date',
            'Fournisseur',
            'Montant',
            'Validation',
            'Livraison',
            'Libellé'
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

    /** A2 et lot F : vraies dates Excel (jj-mm-aaaa) ; montant au format des états. */
    public function columnFormats(): array
    {
        return ['C' => FormatDate::EXCEL, 'E' => \App\Exports\Etats\FeuilleEtat::FORMAT_MONTANT];
    }
}

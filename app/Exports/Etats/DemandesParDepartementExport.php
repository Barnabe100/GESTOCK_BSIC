<?php

namespace App\Exports\Etats;

use App\Etats\EtatsDemandes;
use Maatwebsite\Excel\Concerns\FromArray;
use Maatwebsite\Excel\Concerns\WithStyles;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;

/** État des demandes par département (Excel), aligné sur le PDF (App\Etats\EtatsDemandes). */
class DemandesParDepartementExport implements FromArray, WithStyles
{
    public function __construct(
        private $dateDebut,
        private $dateFin,
        private $departementId = null,
        private ?array $etat = null
    ) {
    }

    public function array(): array
    {
        return [];
    }

    public function styles(Worksheet $sheet)
    {
        // État déjà calculé par le contrôleur (même calcul que le PDF), sinon calculé ici.
        $etat = $this->etat ?? EtatsDemandes::etat('departement', [
            'date_debut' => $this->dateDebut,
            'date_fin' => $this->dateFin,
            'departement_id' => $this->departementId,
        ]);

        FeuilleDemandes::ecrire($sheet, $etat, 'ÉTAT DES DEMANDES PAR DÉPARTEMENT', $this->dateDebut, $this->dateFin);
    }
}

<?php

namespace App\Exports;

use App\Support\FormatDate;
use Maatwebsite\Excel\Concerns\FromArray;
use Maatwebsite\Excel\Concerns\ShouldAutoSize;
use Maatwebsite\Excel\Concerns\WithStyles;
use Maatwebsite\Excel\Concerns\WithTitle;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;

/** D-01d : état d'un inventaire au format Excel (mêmes données que le PDF). */
class EtatInventaireExport implements FromArray, ShouldAutoSize, WithStyles, WithTitle
{
    public function __construct(private array $donnees)
    {
    }

    public function title(): string
    {
        return 'Inventaire '.$this->donnees['entete']['reference'];
    }

    public function array(): array
    {
        $e = $this->donnees['entete'];
        $t = $this->donnees['totaux'];
        $date = fn ($d) => $d ? FormatDate::jour($d) : '—';

        $lignes = [
            ['ÉTAT D’INVENTAIRE '.$e['reference']],
            ['Type', $e['type'], 'Libellé', $e['libelle'] ?? '—'],
            ['Comptage du', $date($e['date_debut']), 'au', $date($e['date_fin'])],
            ['Statut', $e['statut'], 'Créé par', $e['cree_par']],
            ['Soumis par', $e['soumis_par'].' ('.$date($e['soumis_le']).')', 'Validé par', $e['valide_par'].' ('.$date($e['valide_le']).')'],
            [],
            ['CODE', 'ARTICLE', 'COMPTAGE', 'STOCK THÉORIQUE', 'QUANTITÉ PHYSIQUE', 'ÉCART', 'AJUSTEMENT', 'MOTIF DE L’ÉCART', 'COMPTÉ PAR', 'COMPTÉ LE'],
        ];
        foreach ($this->donnees['lignes'] as $l) {
            $lignes[] = [$l['code'], $l['libelle'], $l['statut'], $l['theorique'], $l['physique'], $l['ecart'], $l['ajustement'], $l['motif'], $l['compte_par'], $l['compte_le'] ? FormatDate::jourHeure($l['compte_le']) : null];
        }
        $lignes[] = [];
        $lignes[] = ['Articles', $t['articles'], 'Comptés', $t['comptes'], 'Non comptés', $t['non_comptes'], 'Surplus', $t['surplus'], 'Manques', $t['manques']];

        return $lignes;
    }

    public function styles(Worksheet $sheet)
    {
        return [1 => ['font' => ['bold' => true, 'size' => 13]], 7 => ['font' => ['bold' => true]]];
    }
}

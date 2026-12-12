<?php

namespace App\Exports\Etats;

use App\Etats\FormatEtat;
use App\Etats\Presentation;
use App\Etats\Valorisation;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\Shared\Date;
use PhpOffice\PhpSpreadsheet\Style\Alignment;
use PhpOffice\PhpSpreadsheet\Style\Border;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;

/**
 * Mise en forme commune des états Excel, alignée sur les PDF : même titre
 * (police, taille, graisse, alignement), même période, mêmes en-têtes, mêmes
 * lignes de catégorie et de total. Les dates sont de vraies dates Excel au
 * format jj-mm-aaaa (triables et filtrables), les montants des nombres.
 */
final class FeuilleEtat
{
    public const FORMAT_DATE = \App\Support\FormatDate::EXCEL;

    public const FORMAT_MONTANT = '#,##0';

    public const FORMAT_CMUP = '#,##0.00';

    public const FORMAT_QUANTITE = '#,##0';

    /*
     * Les exports Excel existants n'ont aucun fond sur les en-têtes, les lignes
     * de groupe ni les totaux (texte gras et bordures) : apparence conservée.
     * Seul le message « aucune donnée » garde son fond gris D9D9D9 d'origine.
     */

    /**
     * Lignes « bandeau » (section, total) : ligne => dernière colonne du
     * libellé. Elles ne sont pas fusionnées (le tri et le filtre Excel restent
     * possibles) : le libellé déborde visuellement sur les cellules vides,
     * sans bordure intérieure.
     *
     * @var array<int, int>
     */
    private array $bandeaux = [];

    public function __construct(public readonly Worksheet $feuille, public readonly int $colonnes)
    {
    }

    public function col(int $index): string
    {
        return Coordinate::stringFromColumnIndex($index);
    }

    private function plage(int $ligne, int $de = 1, ?int $a = null): string
    {
        return $this->col($de).$ligne.':'.$this->col($a ?? $this->colonnes).$ligne;
    }

    /**
     * Titre (ligne 3) et période (ligne 4), fusionnés sur toute la largeur,
     * centrés, renvoyés à la ligne au besoin (deux lignes au maximum).
     */
    public function titre(string $titre, ?string $periode = null): void
    {
        $f = $this->feuille;
        $f->mergeCells($this->plage(3));
        $f->setCellValue('A3', $titre);
        $f->getStyle($this->plage(3))->applyFromArray([
            'font' => ['bold' => true, 'size' => 14, 'name' => 'Calibri', 'color' => ['rgb' => '000000']],
            'alignment' => ['horizontal' => Alignment::HORIZONTAL_CENTER, 'vertical' => Alignment::VERTICAL_CENTER, 'wrapText' => true],
        ]);
        $f->getRowDimension(3)->setRowHeight(mb_strlen($titre) > 12 * $this->colonnes ? 38 : 22);

        if ($periode !== null) {
            $f->mergeCells($this->plage(4));
            $f->setCellValue('A4', $periode);
            $f->getStyle($this->plage(4))->applyFromArray([
                'font' => ['bold' => true, 'size' => 11, 'name' => 'Calibri'],
                'alignment' => ['horizontal' => Alignment::HORIZONTAL_CENTER],
            ]);
        }
    }

    /** Ligne d'en-têtes ; $fusions : [[colDébut, colFin, libellé]] pour une ligne d'en-têtes groupés. */
    public function entetes(int $ligne, array $libelles): void
    {
        foreach (array_values($libelles) as $i => $libelle) {
            if ($libelle !== null) {
                $this->feuille->setCellValue($this->col($i + 1).$ligne, $libelle);
            }
        }
        $this->styleEntete($this->plage($ligne));
    }

    public function styleEntete(string $plage): void
    {
        $this->feuille->getStyle($plage)->applyFromArray([
            'font' => ['bold' => true],
            'alignment' => ['horizontal' => Alignment::HORIZONTAL_CENTER, 'vertical' => Alignment::VERTICAL_CENTER, 'wrapText' => true],
        ]);
    }

    /** Ligne de section (« AGENCE : … », « CATÉGORIE : … »), sans fusion. */
    public function section(int $ligne, string $texte): void
    {
        $this->bandeaux[$ligne] = $this->colonnes;
        $this->feuille->setCellValue('A'.$ligne, $texte);
        $this->feuille->getStyle($this->plage($ligne))->applyFromArray([
            'font' => ['bold' => true],
            'alignment' => ['horizontal' => Alignment::HORIZONTAL_LEFT],
        ]);
    }

    /** Ligne de total : libellé en colonne A (sans fusion) jusqu'à la colonne qui précède les montants. */
    public function total(int $ligne, string $libelle, array $montants): void
    {
        $premiere = min(array_keys($montants));
        $this->bandeaux[$ligne] = max(1, $premiere - 1);
        $this->feuille->setCellValue('A'.$ligne, $libelle);
        foreach ($montants as $colonne => $total) {
            $this->montant($this->col($colonne).$ligne, $total['valeur']);
        }
        $this->feuille->getStyle($this->plage($ligne))->getFont()->setBold(true);
        $this->feuille->getStyle('A'.$ligne)->getAlignment()->setHorizontal(Alignment::HORIZONTAL_LEFT);
        if (collect($montants)->contains('partiel', true)) {
            $this->feuille->setCellValue('A'.$ligne, $libelle.' *');
        }
    }

    /** Vraie date Excel (nombre de série) au format jj-mm-aaaa. */
    public function date(string $cellule, $valeur): void
    {
        $date = FormatEtat::carbon($valeur);
        if ($date === null) {
            return;
        }
        $this->feuille->setCellValue($cellule, Date::PHPToExcel($date->copy()->startOfDay()));
        $this->feuille->getStyle($cellule)->getNumberFormat()->setFormatCode(self::FORMAT_DATE);
    }

    /** Convertit en vraies dates Excel les dates écrites en texte dans une colonne (lignes $de à $a). */
    public function datesColonne(string $colonne, int $de, int $a): void
    {
        for ($l = $de; $l <= $a; $l++) {
            $valeur = $this->feuille->getCell($colonne.$l)->getValue();
            if (is_string($valeur) && $valeur !== '') {
                $this->date($colonne.$l, $valeur);
            }
        }
    }

    /** Montant entier ; « — » (texte) s'il n'est pas déterminable. */
    public function montant(string $cellule, ?float $valeur): void
    {
        $this->nombre($cellule, $valeur, self::FORMAT_MONTANT);
    }

    public function cmup(string $cellule, ?float $valeur): void
    {
        $this->nombre($cellule, $valeur, self::FORMAT_CMUP);
    }

    public function quantite(string $cellule, $valeur): void
    {
        $this->nombre($cellule, $valeur === null ? null : (float) $valeur, self::FORMAT_QUANTITE, '');
    }

    private function nombre(string $cellule, ?float $valeur, string $format, string $absent = '—'): void
    {
        if ($valeur === null) {
            $this->feuille->setCellValueExplicit($cellule, $absent, \PhpOffice\PhpSpreadsheet\Cell\DataType::TYPE_STRING);
            $this->feuille->getStyle($cellule)->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);

            return;
        }
        $this->feuille->setCellValue($cellule, $valeur);
        $this->feuille->getStyle($cellule)->getNumberFormat()->setFormatCode($format);
    }

    public function texte(string $cellule, ?string $valeur): void
    {
        $this->feuille->setCellValueExplicit($cellule, (string) $valeur, \PhpOffice\PhpSpreadsheet\Cell\DataType::TYPE_STRING);
    }

    /** Message d'absence de données, sur toute la largeur. */
    public function aucuneDonnee(int $ligne): void
    {
        $this->feuille->mergeCells($this->plage($ligne));
        $this->feuille->setCellValue('A'.$ligne, 'AUCUNE DONNÉE DISPONIBLE POUR LA PÉRIODE SÉLECTIONNÉE');
        $this->feuille->getStyle($this->plage($ligne))->applyFromArray([
            'font' => ['bold' => true, 'size' => 12],
            'alignment' => ['horizontal' => Alignment::HORIZONTAL_CENTER],
            'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => 'D9D9D9']],
        ]);
    }

    /** Bordures fines du tableau et centrage des cellules (comme les PDF). */
    public function bordures(int $de, int $a): void
    {
        if ($a < $de) {
            return;
        }
        $plage = 'A'.$de.':'.$this->col($this->colonnes).$a;
        $this->feuille->getStyle($plage)->applyFromArray([
            'borders' => ['allBorders' => ['borderStyle' => Border::BORDER_THIN]],
            'alignment' => ['vertical' => Alignment::VERTICAL_CENTER],
        ]);

        // Bandeaux : pas de bordure intérieure sous le libellé (aspect d'une fusion).
        foreach ($this->bandeaux as $ligne => $fin) {
            if ($ligne < $de || $ligne > $a || $fin < 2) {
                continue;
            }
            for ($c = 1; $c <= $fin; $c++) {
                $bordures = $this->feuille->getStyle($this->col($c).$ligne)->getBorders();
                $c > 1 && $bordures->getLeft()->setBorderStyle(Border::BORDER_NONE);
                $c < $fin && $bordures->getRight()->setBorderStyle(Border::BORDER_NONE);
            }
        }
    }

    /** Filtre automatique sur la ligne d'en-têtes et les données (tri et filtre Excel). */
    public function filtre(int $ligneEntete, int $derniere): void
    {
        if ($derniere > $ligneEntete) {
            $this->feuille->setAutoFilter('A'.$ligneEntete.':'.$this->col($this->colonnes).$derniere);
        }
    }

    /**
     * Renvoi à la ligne des colonnes de texte (intitulés longs entièrement
     * lisibles), hors bandeaux dont le libellé doit déborder.
     *
     * @param  list<string>  $colonnes  lettres de colonnes
     */
    public function retourALaLigne(array $colonnes, int $de, int $a): void
    {
        for ($l = $de; $l <= $a; $l++) {
            if (isset($this->bandeaux[$l])) {
                continue;
            }
            foreach ($colonnes as $c) {
                $this->feuille->getStyle($c.$l)->getAlignment()->setWrapText(true);
            }
        }
    }

    /** Notes (total partiel, limites de données) sous le tableau ; renvoie la ligne suivante. */
    public function notes(int $ligne, array $lacunes, bool $totalPartiel = false): int
    {
        $messages = Valorisation::messagesLacunes($lacunes);
        if ($totalPartiel) {
            array_unshift($messages, Presentation::NOTE_TOTAL_PARTIEL);
        }
        if ($messages === []) {
            return $ligne;
        }
        $ligne++;
        // Sans fusion ni renvoi à la ligne : le texte déborde sur les cellules
        // vides et reste entièrement lisible, hors de la plage filtrée.
        foreach (array_merge(['Limites des données :'], $messages) as $i => $m) {
            $this->feuille->setCellValue('A'.$ligne, $m);
            $this->feuille->getStyle('A'.$ligne)->getFont()->setItalic(true)->setBold($i === 0);
            $ligne++;
        }

        return $ligne;
    }

    /**
     * Tableau regroupé par catégorie (structure de Presentation::parCategorie) :
     * ligne « CATÉGORIE : … », lignes de détail écrites par $ecrire($ligne, $donnees),
     * total de catégorie et total général pour les colonnes $totaux [colonne => clé].
     * $sousGroupe : clé de regroupement secondaire (ex. article_id) avec ligne « INTITULÉ : … ».
     * $totalGeneral : false quand l'appelant totalise lui-même (ex. total par agence).
     * Renvoie la dernière ligne écrite.
     */
    public function parCategorie(int $ligne, array $etat, callable $ecrire, array $totaux = [], ?string $sousGroupe = null, bool $totalGeneral = true): int
    {
        $ligne--;
        foreach ($etat['groupes'] as $categorie => $groupe) {
            $this->section(++$ligne, 'CATÉGORIE : '.\App\Etats\Classement::majuscules($categorie));
            $blocs = $sousGroupe === null
                ? [$groupe['lignes']]
                : collect($groupe['lignes'])->groupBy($sousGroupe)->map->all()->values()->all();
            foreach ($blocs as $lignes) {
                if ($sousGroupe !== null) {
                    $this->section(++$ligne, 'INTITULÉ : '.\App\Etats\Classement::majuscules($lignes[0]['article']));
                }
                foreach ($lignes as $donnees) {
                    $ecrire(++$ligne, $donnees);
                }
            }
            if ($totaux) {
                $this->total(++$ligne, 'TOTAL CATÉGORIE '.\App\Etats\Classement::majuscules($categorie), $this->totauxColonnes($totaux, $groupe['totaux']));
            }
        }
        if ($totalGeneral && $totaux && $etat['groupes']) {
            $this->total(++$ligne, 'TOTAL GÉNÉRAL', $this->totauxColonnes($totaux, $etat['totaux']));
        }

        return $ligne;
    }

    private function totauxColonnes(array $colonnes, array $totaux): array
    {
        $resultat = [];
        foreach ($colonnes as $colonne => $cle) {
            $resultat[$colonne] = $totaux[$cle];
        }

        return $resultat;
    }

    /** Largeurs de colonnes fixes (en caractères), lisibles et stables. */
    public function largeurs(array $largeurs): void
    {
        foreach (array_values($largeurs) as $i => $l) {
            $this->feuille->getColumnDimension($this->col($i + 1))->setWidth($l);
        }
    }
}

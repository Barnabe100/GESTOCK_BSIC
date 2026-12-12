<?php

namespace App\Exports\Etats;

use App\Etats\Classement;
use App\Etats\FormatEtat;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;

/**
 * Feuille Excel commune des états « demandes par agence » et « par
 * département », construite à partir de App\Etats\EtatsDemandes::etat() :
 * mêmes groupes, tri, colonnes (dont N° DEMANDE), valeurs et totaux que le PDF.
 */
final class FeuilleDemandes
{
    public const ENTETES = ['DATE', 'N° DEMANDE', 'ARTICLE', 'UTILISATEUR', 'NB DEMANDÉ', 'NB ACCORDÉ', 'CMUP', 'VALEUR'];

    public static function ecrire(Worksheet $sheet, array $etat, string $titre, $dateDebut, $dateFin): void
    {
        $f = new FeuilleEtat($sheet, count(self::ENTETES));
        $f->titre($titre, FormatEtat::periode($dateDebut, $dateFin));
        $f->entetes(5, self::ENTETES);

        $l = 5;
        if ($etat['groupes'] === []) {
            $f->aucuneDonnee(++$l);
        }
        foreach ($etat['groupes'] as $groupe) {
            $f->section(++$l, $etat['libelle'].' : '.Classement::majuscules($groupe['nom']));
            $l = $f->parCategorie($l + 1, ['groupes' => $groupe['categories'], 'totaux' => $groupe['totaux']], function (int $ligne, array $d) use ($f) {
                $f->date('A'.$ligne, $d['date']);
                $f->texte('B'.$ligne, $d['numero']);
                $f->texte('C'.$ligne, $d['article']);
                $f->texte('D'.$ligne, $d['utilisateur']);
                $f->quantite('E'.$ligne, $d['demande']);
                $f->quantite('F'.$ligne, $d['accorde']);
                $f->cmup('G'.$ligne, $d['cmp']);
                $f->montant('H'.$ligne, $d['valeur']);
            }, [8 => 'valeur'], null, false);
            $f->total(++$l, $etat['libelleTotal'].' '.Classement::majuscules($groupe['nom']), [8 => $groupe['totaux']['valeur']]);
        }
        if ($etat['groupes'] !== []) {
            $f->total(++$l, 'TOTAL GÉNÉRAL', [8 => $etat['totaux']['valeur']]);
        }

        $f->bordures(5, $l);
        if ($etat['groupes'] !== []) {
            $f->filtre(5, $l);
            $f->retourALaLigne(['C', 'D'], 6, $l);
        }
        $f->notes($l + 1, $etat['lacunes'], $etat['totaux']['valeur']['partiel']);
        $f->largeurs([12, 18, 32, 24, 12, 12, 14, 16]);
    }
}

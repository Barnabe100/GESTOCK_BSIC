<?php

namespace App\Etats;

/**
 * Regroupement par catégorie et totaux, partagés par les vues PDF et les
 * exports Excel (aucune règle dupliquée entre les deux formats).
 */
final class Presentation
{
    /**
     * @param  list<array>  $lignes  lignes à plat (clés « categorie » et « article »)
     * @param  list<string>  $clesTotaux  colonnes additionnées (montants)
     * @param  list<string>  $suivants  critères départageant deux lignes d'un même article
     * @return array{groupes: array<string, array{lignes: list<array>, totaux: array<string, array{valeur: float, partiel: bool}>}>, totaux: array<string, array{valeur: float, partiel: bool}>}
     */
    public static function parCategorie(array $lignes, array $clesTotaux = [], array $suivants = []): array
    {
        $groupes = [];
        foreach (Classement::parCategorie($lignes, 'categorie', 'article', $suivants) as $categorie => $liste) {
            $groupes[$categorie] = ['lignes' => $liste, 'totaux' => self::totaux($liste, $clesTotaux)];
        }

        return ['groupes' => $groupes, 'totaux' => self::totaux($lignes, $clesTotaux)];
    }

    /**
     * Somme des montants déterminables ; « partiel » signale qu'au moins un
     * montant n'est pas déterminable (CMUP inconnu), sans l'inventer.
     *
     * @return array<string, array{valeur: float, partiel: bool}>
     */
    public static function totaux(array $lignes, array $cles): array
    {
        $totaux = [];
        foreach ($cles as $cle) {
            $somme = 0.0;
            $partiel = false;
            foreach ($lignes as $l) {
                if (($l[$cle] ?? null) === null) {
                    $partiel = true;
                } else {
                    $somme += (float) $l[$cle];
                }
            }
            $totaux[$cle] = ['valeur' => $somme, 'partiel' => $partiel];
        }

        return $totaux;
    }

    /** Total présenté : « 12 500 » ou « 12 500 * » s'il est partiel. */
    public static function total(array $total): string
    {
        return FormatEtat::montant($total['valeur']).($total['partiel'] ? ' *' : '');
    }

    /**
     * Limites de données portées par les lignes affichées (clé « causes » :
     * natures de Valorisation), au format attendu par messagesLacunes().
     *
     * @return array<string, array<int, string>>
     */
    public static function lacunes(array $lignes): array
    {
        $lacunes = [];
        foreach ($lignes as $l) {
            foreach ($l['causes'] ?? [] as $nature) {
                $lacunes[$nature][$l['article_id']] = $l['article'];
            }
        }

        return $lacunes;
    }

    public const NOTE_TOTAL_PARTIEL = '* Total partiel : au moins un montant n’est pas déterminable (CMUP inconnu, voir les limites ci-dessous).';
}

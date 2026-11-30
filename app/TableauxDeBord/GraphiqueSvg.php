<?php

namespace App\TableauxDeBord;

/**
 * Géométrie des graphiques des tableaux de bord, rendus en SVG côté serveur
 * (l'application ne charge aucune bibliothèque de graphiques). Les valeurs
 * sont affichées au-dessus de chaque point et rappelées au survol (C5, D4,
 * F6). Aucune donnée supplémentaire n'est transmise.
 */
final class GraphiqueSvg
{
    public const LARGEUR = 560;

    public const HAUTEUR = 220;

    private const MARGE_HAUT = 22;

    private const MARGE_BAS = 34;

    private const MARGE_GAUCHE = 12;

    /**
     * @param  list<string>  $mois  « AAAA-MM »
     * @param  list<array{libelle: string, couleur: string, valeurs: list<int>, forme?: string}>  $series
     *                                                                                                     forme : « barres » (défaut) ou « courbe »
     */
    public static function construire(array $mois, array $series): array
    {
        $n = max(1, count($mois));
        $max = max(1, ...array_map(fn ($s) => max([0, ...$s['valeurs']]), $series));
        $zone = self::HAUTEUR - self::MARGE_HAUT - self::MARGE_BAS;
        $pas = (self::LARGEUR - 2 * self::MARGE_GAUCHE) / $n;
        $barres = array_values(array_filter($series, fn ($s) => ($s['forme'] ?? 'barres') === 'barres'));
        $largeurBarre = count($barres) > 0 ? min(26, ($pas - 8) / count($barres)) : 0;
        $y = fn (int $v) => self::MARGE_HAUT + $zone - ($v / $max) * $zone;

        $elements = ['barres' => [], 'courbes' => [], 'etiquettes' => [], 'legende' => []];

        foreach ($series as $s) {
            $elements['legende'][] = ['libelle' => $s['libelle'], 'couleur' => $s['couleur']];
        }

        foreach ($mois as $i => $m) {
            $centre = self::MARGE_GAUCHE + $pas * $i + $pas / 2;
            $elements['etiquettes'][] = ['x' => round($centre, 1), 'y' => self::HAUTEUR - 10, 'texte' => Indicateurs::libelleMois($m)];

            foreach ($barres as $j => $s) {
                $v = (int) ($s['valeurs'][$i] ?? 0);
                $x = $centre - (count($barres) * $largeurBarre) / 2 + $j * $largeurBarre;
                $haut = $y($v);
                $elements['barres'][] = [
                    'x' => round($x, 1), 'y' => round($haut, 1), 'largeur' => round($largeurBarre - 2, 1),
                    'hauteur' => round(self::MARGE_HAUT + $zone - $haut, 1), 'couleur' => $s['couleur'],
                    'titre' => $s['libelle'].' '.Indicateurs::libelleMois($m).' : '.$v, 'valeur' => $v,
                    'tx' => round($x + ($largeurBarre - 2) / 2, 1), 'ty' => round($haut - 4, 1),
                ];
            }
        }

        foreach ($series as $s) {
            if (($s['forme'] ?? 'barres') !== 'courbe') {
                continue;
            }
            $points = [];
            foreach ($mois as $i => $m) {
                $v = (int) ($s['valeurs'][$i] ?? 0);
                $points[] = ['x' => round(self::MARGE_GAUCHE + $pas * $i + $pas / 2, 1), 'y' => round($y($v), 1), 'valeur' => $v,
                    'titre' => $s['libelle'].' '.Indicateurs::libelleMois($m).' : '.$v];
            }
            $elements['courbes'][] = ['couleur' => $s['couleur'], 'points' => $points,
                'trace' => implode(' ', array_map(fn ($p) => $p['x'].','.$p['y'], $points))];
        }

        $elements['largeur'] = self::LARGEUR;
        $elements['hauteur'] = self::HAUTEUR;
        $elements['base'] = self::MARGE_HAUT + $zone;

        return $elements;
    }
}

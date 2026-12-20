<?php

namespace App\Formulaires;

use Illuminate\Http\Request;

/**
 * Refonte des formulaires : lignes saisies dans un formulaire à lignes
 * dynamiques (demande, commande), sous la forme lignes[clé][champ].
 *
 * Les lignes laissées entièrement vides sont ignorées ; la clé de chaque
 * ligne est conservée pour afficher l'erreur sous la bonne ligne après un
 * échec de validation (les valeurs saisies sont réaffichées telles quelles).
 */
final class LignesSaisies
{
    /** Capacité des colonnes entières (INT signé) : contrôle technique, pas une règle métier. */
    public const QUANTITE_MAX = 2147483647;

    /** Capacité des colonnes DECIMAL(10,2) (montant, prix unitaire). */
    public const MONTANT_MAX = 99999999.99;

    /** Nombre maximal de lignes envoyées en une fois (protection technique). */
    public const LIGNES_MAX = 200;

    /** Champ caché indiquant que le formulaire transmet ses lignes (modification). */
    public const MARQUEUR = 'avec_lignes';

    /**
     * @param  list<string>  $champs  champs qui, tous vides, rendent la ligne vide
     * @return array<string|int, array<string, mixed>>|null  null si « lignes » n'est pas un tableau
     */
    public static function depuis(Request $request, array $champs): ?array
    {
        $brut = $request->input('lignes', []);

        if ($brut === null || $brut === '') {
            return [];
        }

        if (! is_array($brut)) {
            return null;
        }

        $lignes = [];

        foreach ($brut as $cle => $ligne) {
            if (! is_array($ligne)) {
                $lignes[$cle] = $ligne;

                continue;
            }

            $vide = true;
            foreach ($champs as $champ) {
                if (! self::estVide($ligne[$champ] ?? null)) {
                    $vide = false;
                    break;
                }
            }

            if (! $vide) {
                $lignes[$cle] = $ligne;
            }
        }

        return $lignes;
    }

    /**
     * Lignes à réafficher dans le formulaire : saisie précédente (après un
     * échec de validation) sinon lignes initiales. Clés conservées.
     *
     * @param  array<string|int, array<string, mixed>>  $initiales
     * @return array<string|int, array<string, mixed>>
     */
    public static function aAfficher(array $initiales): array
    {
        $anciennes = old('lignes');

        if (is_array($anciennes)) {
            return array_filter($anciennes, 'is_array');
        }

        // Après un échec de validation d'un formulaire envoyé sans aucune ligne,
        // on ne réaffiche pas les lignes initiales supprimées par l'utilisateur.
        if (old(self::MARQUEUR) !== null) {
            return [];
        }

        return $initiales;
    }

    /** Prochaine clé numérique libre pour une ligne ajoutée à l'écran. */
    public static function prochainIndex(array $lignes): int
    {
        $cles = array_filter(array_keys($lignes), fn ($cle) => is_int($cle) || ctype_digit((string) $cle));

        return $cles === [] ? 0 : max(array_map('intval', $cles)) + 1;
    }

    private static function estVide(mixed $valeur): bool
    {
        return $valeur === null || (is_string($valeur) && trim($valeur) === '');
    }
}

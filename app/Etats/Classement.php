<?php

namespace App\Etats;

use Collator;

/**
 * Classement unique des états : catégories puis articles, par ordre
 * alphabétique croissant français (insensible à la casse, accents traités
 * selon l'ordre du dictionnaire), stable et déterministe.
 *
 * « Sans catégorie » est toujours placée en dernier.
 */
final class Classement
{
    public const SANS_CATEGORIE = 'Sans catégorie';

    private static ?Collator $collator = null;

    /** Extension PHP requise par le classement (déclarée dans composer.json : ext-intl). */
    public const EXTENSION = 'intl';

    public static function disponible(): bool
    {
        return extension_loaded(self::EXTENSION) && class_exists(Collator::class);
    }

    private static function collator(): Collator
    {
        if (self::$collator === null) {
            if (! self::disponible()) {
                // Message explicite au lieu d'une erreur « classe introuvable » ;
                // contrôle préalable : php artisan gestok:verifier-prerequis.
                throw new \RuntimeException('GESTOK : l’extension PHP « intl » est requise pour le classement des états (php artisan gestok:verifier-prerequis).');
            }
            self::$collator = new Collator('fr_FR');
            // Niveau secondaire : les majuscules et minuscules sont équivalentes,
            // les accents départagent seulement des mots autrement identiques.
            self::$collator->setStrength(Collator::SECONDARY);
            self::$collator->setAttribute(Collator::NUMERIC_COLLATION, Collator::ON);
        }

        return self::$collator;
    }

    /** Comparaison française de deux textes ; à égalité, ordre binaire (déterministe). */
    public static function comparer(?string $a, ?string $b): int
    {
        $a = trim((string) $a);
        $b = trim((string) $b);

        return self::collator()->compare($a, $b) ?: strcmp($a, $b);
    }

    /** @param  list<string>  $textes */
    public static function trierTextes(array $textes): array
    {
        usort($textes, [self::class, 'comparer']);

        return $textes;
    }

    public static function comparerCategories(?string $a, ?string $b): int
    {
        $a = blank($a) ? self::SANS_CATEGORIE : $a;
        $b = blank($b) ? self::SANS_CATEGORIE : $b;
        if ($a === self::SANS_CATEGORIE xor $b === self::SANS_CATEGORIE) {
            return $a === self::SANS_CATEGORIE ? 1 : -1;
        }

        return self::comparer($a, $b);
    }

    /**
     * Trie des lignes : catégorie, puis article, puis critères suivants
     * (par exemple la date), puis identifiant pour la stabilité.
     *
     * @param  list<array>  $lignes
     * @param  list<string>  $suivants  clés départageant deux lignes du même article
     */
    public static function trierLignes(array $lignes, string $cleCategorie = 'categorie', string $cleArticle = 'article', array $suivants = []): array
    {
        $ordre = array_keys($lignes);
        usort($ordre, function ($i, $j) use ($lignes, $cleCategorie, $cleArticle, $suivants) {
            $a = $lignes[$i];
            $b = $lignes[$j];
            $r = self::comparerCategories($a[$cleCategorie] ?? null, $b[$cleCategorie] ?? null)
                ?: self::comparer($a[$cleArticle] ?? '', $b[$cleArticle] ?? '');
            foreach ($suivants as $cle) {
                $r = $r ?: strcmp((string) ($a[$cle] ?? ''), (string) ($b[$cle] ?? ''));
            }

            return $r ?: ($i <=> $j);
        });

        return array_map(fn ($i) => $lignes[$i], $ordre);
    }

    /**
     * Regroupe des lignes déjà triées par catégorie, dans l'ordre du classement.
     *
     * @return array<string, list<array>>
     */
    public static function parCategorie(array $lignes, string $cleCategorie = 'categorie', string $cleArticle = 'article', array $suivants = []): array
    {
        $groupes = [];
        foreach (self::trierLignes($lignes, $cleCategorie, $cleArticle, $suivants) as $ligne) {
            $groupes[blank($ligne[$cleCategorie] ?? null) ? self::SANS_CATEGORIE : $ligne[$cleCategorie]][] = $ligne;
        }

        return $groupes;
    }

    /** Majuscules françaises (accents conservés : « Siège » devient « SIÈGE »). */
    public static function majuscules(?string $texte): string
    {
        return mb_strtoupper((string) $texte, 'UTF-8');
    }
}

<?php

namespace App\Articles;

use App\Models\Article;
use App\Models\TypeArticle;

/**
 * Lot E5 : règle UNIQUE de codification des articles, appliquée côté serveur
 * à la création et à la modification.
 *
 * Code article = code du type d'article + « _ » + suffixe propre à l'article
 * (ex. ARTIMP_001, ARTIMP_PAPIER, MATINF_ORDINATEUR).
 *
 * Suffixe : lettres majuscules et chiffres, tirets autorisés à l'intérieur
 * (convention déjà présente dans les codes, ex. ART-00001) ; espaces de
 * début et de fin retirés et lettres passées en majuscules à la SAISIE.
 * L'underscore est réservé au séparateur. Les codes déjà enregistrés ne sont
 * jamais réécrits automatiquement.
 */
final class CodificationArticle
{
    public const SEPARATEUR = '_';

    /**
     * Segment de code (code du type ET suffixe de l'article) : A-Z et 0-9,
     * tirets intérieurs seulement ; ni espace, ni underscore (séparateur).
     */
    public const MOTIF_SEGMENT = '/^[A-Z0-9](?:[A-Z0-9-]*[A-Z0-9])?$/';

    /** Suffixe : même format que le code du type. */
    public const MOTIF_SUFFIXE = self::MOTIF_SEGMENT;

    /** Code d'un type : court, pour laisser la place au suffixe dans articles.code. */
    public const LONGUEUR_MAX_CODE_TYPE = 50;

    public const MESSAGE_FORMAT_TYPE = 'Le code du type d’article ne peut contenir que des lettres majuscules, des chiffres et des tirets intérieurs, sans espace ni underscore (ex. ARTIMP, MAT-INF).';

    /** Longueur de la colonne articles.code. */
    public const LONGUEUR_MAX = 255;

    public const MESSAGE_FORMAT = 'Le code spécifique de l’article ne peut contenir que des lettres majuscules, des chiffres et des tirets intérieurs (ex. 001, PAPIER, A4-80G).';

    public static function prefixe(TypeArticle $type): string
    {
        return $type->code.self::SEPARATEUR;
    }

    /** Espaces (y compris insécables) retirés en début et fin, lettres en majuscules. */
    public static function normaliserSuffixe(mixed $suffixe): string
    {
        $suffixe = is_scalar($suffixe) ? (string) $suffixe : '';

        return mb_strtoupper((string) preg_replace('/^[\s\x{00A0}\x{202F}]+|[\s\x{00A0}\x{202F}]+$/u', '', $suffixe));
    }

    public static function suffixeValide(string $suffixe): bool
    {
        return (bool) preg_match(self::MOTIF_SUFFIXE, $suffixe);
    }

    /** Le code respecte-t-il la codification de ce type ? */
    public static function estConforme(?string $code, ?TypeArticle $type): bool
    {
        return self::suffixe($code, $type) !== null;
    }

    /** Suffixe d'un code conforme à ce type, sinon null (code ancien ou d'un autre type). */
    public static function suffixe(?string $code, ?TypeArticle $type): ?string
    {
        if (! $type || ! is_string($code) || ! str_starts_with($code, self::prefixe($type))) {
            return null;
        }

        $suffixe = substr($code, strlen(self::prefixe($type)));

        return self::suffixeValide($suffixe) ? $suffixe : null;
    }

    /** Complément E5 : le code d'un type respecte-t-il la règle ? */
    public static function codeTypeConforme(?string $code): bool
    {
        return is_string($code)
            && mb_strlen($code) <= self::LONGUEUR_MAX_CODE_TYPE
            && (bool) preg_match(self::MOTIF_SEGMENT, $code);
    }

    /** Raison de la non-conformité d'un code de type (null s'il est conforme). */
    public static function raisonNonConformiteType(?string $code): ?string
    {
        if (self::codeTypeConforme($code)) {
            return null;
        }
        if (! is_string($code) || trim($code) === '') {
            return 'code vide';
        }
        if (mb_strlen($code) > self::LONGUEUR_MAX_CODE_TYPE) {
            return 'plus de '.self::LONGUEUR_MAX_CODE_TYPE.' caractères';
        }

        $raisons = [];
        if (preg_match('/\s/u', $code)) {
            $raisons[] = 'espace';
        }
        if (str_contains($code, self::SEPARATEUR)) {
            $raisons[] = 'underscore';
        }
        if (preg_match('/\p{Ll}/u', $code)) {
            $raisons[] = 'minuscules';
        }
        if (preg_match('/[^A-Za-z0-9\-\s_]/u', $code)) {
            $raisons[] = 'caractère non autorisé';
        }
        if (preg_match('/^-|-$/', $code)) {
            $raisons[] = 'tiret en début ou en fin';
        }

        return $raisons ? implode(', ', $raisons) : 'format non conforme';
    }

    /**
     * Complément E5 : contrôle d'un NOUVEAU code de type (création, ou
     * modification explicite) : saisie normalisée (espaces de bord retirés,
     * majuscules), format, longueur, unicité (types archivés compris, comme
     * la règle unique:type_articles existante).
     *
     * @return array{0: ?string, 1: ?string} [code normalisé, erreur]
     */
    public static function validerCodeType(mixed $code, ?int $typeIgnore = null): array
    {
        $code = self::normaliserSuffixe($code);

        if ($code === '') {
            return [null, 'Le code du type d’article est obligatoire.'];
        }
        if (mb_strlen($code) > self::LONGUEUR_MAX_CODE_TYPE) {
            return [null, 'Le code du type d’article ne peut pas dépasser '.self::LONGUEUR_MAX_CODE_TYPE.' caractères.'];
        }
        if (! preg_match(self::MOTIF_SEGMENT, $code)) {
            return [null, self::MESSAGE_FORMAT_TYPE];
        }

        $existe = TypeArticle::where('code', $code)
            ->when($typeIgnore, fn ($q) => $q->whereKeyNot($typeIgnore))
            ->exists();
        if ($existe) {
            return [null, "Le code « {$code} » est déjà utilisé par un autre type d’article."];
        }

        return [$code, null];
    }

    /** Articles de ce type dont le code porte le préfixe actuel du type. */
    public static function articlesCodifies(TypeArticle $type): int
    {
        if ($type->code === null || $type->code === '') {
            return 0;
        }

        // Comparaison exacte (sensible à la casse), indépendante de la collation.
        $prefixe = self::prefixe($type);

        return Article::where('type_article_id', $type->id)
            ->pluck('code')
            ->filter(fn ($code) => is_string($code) && str_starts_with($code, $prefixe))
            ->count();
    }

    /**
     * Construit et contrôle le code final. Le suffixe vient du champ
     * code_suffixe ; à défaut, d'un code complet transmis (requête directe),
     * qui doit alors commencer exactement par le préfixe du type.
     *
     * @return array{0: ?string, 1: array<string, string>} [code final, erreurs par champ]
     */
    public static function construire(?TypeArticle $type, mixed $suffixe, mixed $codeComplet = null, ?int $articleIgnore = null): array
    {
        if (! $type) {
            return [null, ['type_article_id' => 'Le type d’article sélectionné est invalide.']];
        }

        if ($type->code === null || trim((string) $type->code) === '') {
            return [null, ['type_article_id' => 'Ce type d’article n’a pas de code : il ne peut pas servir à codifier un article.']];
        }

        // Complément E5 : un type dont le code (ancien) n'est pas conforme ne
        // codifie aucun article tant que son code n'a pas été régularisé.
        if (! self::codeTypeConforme($type->code)) {
            return [null, ['type_article_id' => "Le code du type d’article « {$type->code} » n’est pas conforme : régularisez-le (fiche du type d’article) avant de codifier un article de ce type."]];
        }

        $prefixe = self::prefixe($type);

        if ($suffixe === null && $codeComplet !== null) {
            $codeComplet = is_scalar($codeComplet) ? trim((string) $codeComplet) : '';
            if (! str_starts_with(mb_strtoupper($codeComplet), mb_strtoupper($prefixe))) {
                return [null, ['code_suffixe' => "Le code de l’article doit commencer par « {$prefixe} » (code du type d’article suivi de « _ »)."]];
            }
            $suffixe = substr($codeComplet, strlen($prefixe));
        }

        $suffixe = self::normaliserSuffixe($suffixe);

        if ($suffixe === '') {
            return [null, ['code_suffixe' => "Le code spécifique de l’article est obligatoire après « {$prefixe} »."]];
        }

        if (! self::suffixeValide($suffixe)) {
            return [null, ['code_suffixe' => self::MESSAGE_FORMAT]];
        }

        $code = $prefixe.$suffixe;

        if (mb_strlen($code) > self::LONGUEUR_MAX) {
            return [null, ['code_suffixe' => 'Le code de l’article ne peut pas dépasser '.self::LONGUEUR_MAX.' caractères.']];
        }

        // Unicité : même règle qu'avant (unique:articles, archivés compris).
        $existe = Article::where('code', $code)
            ->when($articleIgnore, fn ($q) => $q->whereKeyNot($articleIgnore))
            ->exists();
        if ($existe) {
            return [null, ['code_suffixe' => "Le code « {$code} » est déjà utilisé par un autre article."]];
        }

        return [$code, []];
    }
}

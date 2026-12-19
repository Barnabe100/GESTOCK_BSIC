<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Alignement du type de `articles.type_article_id` sur `type_articles.id`
 * (BIGINT UNSIGNED), préalable à la clé étrangère posée par la migration H2e
 * (2026_12_18_000001, M-2).
 *
 * Origine : sur les bases installées avant le 31/07/2026, la migration
 * `create_articles_table` avait déjà été exécutée lorsque la colonne y a été
 * ajoutée ; la colonne a alors été créée hors des migrations du dépôt, parfois
 * en BIGINT SIGNÉ. Une clé étrangère exige le même type et le même signe des
 * deux côtés : la migration H2e échouait (erreur MySQL 3780).
 *
 * Nommée avant H2e pour être exécutée avant elle.
 *
 * - Base déjà conforme (installation neuve, ou base déjà alignée) : AUCUNE
 *   modification.
 * - Base à aligner : colonne entière, NULL autorisé, sans valeur négative,
 *   sans clé étrangère, et `type_articles.id` en BIGINT UNSIGNED : la colonne
 *   passe en BIGINT UNSIGNED NULL DEFAULT NULL. Toutes les valeurs (NULL
 *   compris) sont conservées. Preuve EXACTE : l'association complète
 *   « identifiant d'article => valeur ou NULL » est lue avant et après
 *   l'ALTER TABLE, triée par identifiant, et les deux tableaux doivent être
 *   strictement identiques (===) ; la moindre différence lève une exception.
 * - Toute autre structure : refus explicite, sans modification. Aucune donnée
 *   n'est jamais corrigée automatiquement.
 *
 * Retour arrière : volontairement sans effet ; revenir au type signé
 * recréerait le défaut et empêcherait la clé étrangère H2e.
 */
return new class extends Migration
{
    private const TABLE = 'articles';

    private const COLONNE = 'type_article_id';

    private const REFERENCE = 'type_articles';

    private const ENTIERS = ['tinyint', 'smallint', 'mediumint', 'int', 'bigint'];

    public function up(): void
    {
        if (DB::getDriverName() !== 'mysql') {
            return;
        }

        $col = $this->colonne(self::TABLE, self::COLONNE);
        if ($col === null) {
            $this->refuser('colonne articles.type_article_id absente');
        }
        $avantType = $this->typeLisible($col);

        if ($this->estConforme($col)) {
            Log::info("GESTOK : articles.type_article_id déjà conforme ({$avantType}, NULL autorisé), aucune modification.");

            return;
        }

        $this->exigerStructureAlignable($col, $avantType);

        $avant = $this->statistiques();
        if ($avant['negatives'] > 0) {
            $ids = DB::table(self::TABLE)->where(self::COLONNE, '<', 0)->orderBy('id')->limit(20)->pluck('id')->implode(', ');
            $this->refuser("{$avant['negatives']} article(s) avec un type_article_id négatif (identifiants : {$ids}) ; "
                .'ces valeurs ne peuvent référencer aucun type et ne sont jamais corrigées automatiquement');
        }

        $valeursAvant = $this->valeurs();

        $commentaire = (string) $col->COLUMN_COMMENT;
        DB::statement('ALTER TABLE `'.self::TABLE.'` MODIFY `'.self::COLONNE.'` BIGINT UNSIGNED NULL DEFAULT NULL'
            .($commentaire !== '' ? ' COMMENT '.DB::getPdo()->quote($commentaire) : ''));

        $apresCol = $this->colonne(self::TABLE, self::COLONNE);
        if ($apresCol === null || ! $this->estConforme($apresCol)) {
            $this->nonVerifie('type obtenu : '.($apresCol ? $this->typeLisible($apresCol) : 'colonne absente').', BIGINT UNSIGNED NULL DEFAULT NULL attendu');
        }
        $this->exigerValeursConservees($valeursAvant, $this->valeurs());

        Log::info("GESTOK : articles.type_article_id aligné de {$avantType} vers BIGINT UNSIGNED NULL DEFAULT NULL ; valeurs conservées.", [
            'articles' => $avant['total'],
            'valeurs_renseignees' => $avant['renseignees'],
            'valeurs_null' => $avant['total'] - $avant['renseignees'],
            'somme' => $avant['somme'],
            'verification' => 'comparaison exacte, article par article (identifiant => valeur ou NULL)',
        ]);
    }

    public function down(): void
    {
        // Volontairement sans effet : voir l'en-tête.
    }

    private function colonne(string $table, string $colonne): ?object
    {
        return DB::table('information_schema.COLUMNS')
            ->where('TABLE_SCHEMA', DB::connection()->getDatabaseName())
            ->where('TABLE_NAME', $table)->where('COLUMN_NAME', $colonne)
            ->first(['DATA_TYPE', 'COLUMN_TYPE', 'IS_NULLABLE', 'COLUMN_DEFAULT', 'EXTRA', 'COLUMN_COMMENT']);
    }

    private function nonSigne(object $col): bool
    {
        return str_contains(strtolower((string) $col->COLUMN_TYPE), 'unsigned');
    }

    /** NULL autorisé et valeur par défaut NULL (MySQL : NULL ; MariaDB : chaîne « NULL »). */
    private function nullableSansDefaut(object $col): bool
    {
        return $col->IS_NULLABLE === 'YES'
            && ($col->COLUMN_DEFAULT === null || strtoupper((string) $col->COLUMN_DEFAULT) === 'NULL');
    }

    private function estConforme(object $col): bool
    {
        return strtolower((string) $col->DATA_TYPE) === 'bigint' && $this->nonSigne($col)
            && $this->nullableSansDefaut($col) && trim((string) $col->EXTRA) === '';
    }

    private function typeLisible(object $col): string
    {
        return strtoupper((string) $col->COLUMN_TYPE);
    }

    /** Refus explicite, sans modification, de toute structure autre qu'un entier nullable sans contrainte. */
    private function exigerStructureAlignable(object $col, string $type): void
    {
        if (! in_array(strtolower((string) $col->DATA_TYPE), self::ENTIERS, true)) {
            $this->refuser("type {$type} inattendu (entier attendu)");
        }
        if (! $this->nullableSansDefaut($col)) {
            $this->refuser("colonne {$type} sans NULL autorisé ou avec une valeur par défaut non nulle (".var_export($col->COLUMN_DEFAULT, true).')');
        }
        if (trim((string) $col->EXTRA) !== '') {
            $this->refuser("attribut inattendu « {$col->EXTRA} » sur la colonne {$type}");
        }

        $reference = $this->colonne(self::REFERENCE, 'id');
        if ($reference === null || strtolower((string) $reference->DATA_TYPE) !== 'bigint' || ! $this->nonSigne($reference)) {
            $this->refuser('type_articles.id n’est pas en BIGINT UNSIGNED ('.($reference ? $this->typeLisible($reference) : 'colonne absente')
                .') : l’alignement ne rendrait pas la clé étrangère possible');
        }

        $base = DB::connection()->getDatabaseName();
        $contraintes = DB::table('information_schema.KEY_COLUMN_USAGE')
            ->where(fn ($q) => $q
                ->where(fn ($q) => $q->where('TABLE_SCHEMA', $base)->where('TABLE_NAME', self::TABLE)->where('COLUMN_NAME', self::COLONNE))
                ->orWhere(fn ($q) => $q->where('REFERENCED_TABLE_SCHEMA', $base)->where('REFERENCED_TABLE_NAME', self::TABLE)->where('REFERENCED_COLUMN_NAME', self::COLONNE)))
            ->whereNotNull('REFERENCED_TABLE_NAME')
            ->pluck('CONSTRAINT_NAME')->unique()->values()->all();
        if ($contraintes !== []) {
            $this->refuser('clé(s) étrangère(s) déjà portée(s) par la colonne ('.implode(', ', $contraintes).') malgré un type non conforme');
        }
    }

    /**
     * Association complète « identifiant d'article => valeur ou NULL », triée
     * par identifiant. Les valeurs sont ramenées à leur forme textuelle exacte
     * (aucune conversion numérique susceptible d'arrondir) ; les NULL restent
     * NULL.
     *
     * @return array<int, ?string>
     */
    private function valeurs(): array
    {
        $valeurs = [];
        foreach (DB::table(self::TABLE)->orderBy('id')->get(['id', self::COLONNE]) as $l) {
            $v = $l->{self::COLONNE};
            $valeurs[(int) $l->id] = $v === null ? null : (string) $v;
        }

        return $valeurs;
    }

    /**
     * Preuve de conservation : les deux associations doivent être strictement
     * identiques (mêmes identifiants, dans le même ordre, mêmes valeurs, mêmes
     * NULL). Toute différence interrompt la migration en citant les articles
     * concernés. Publique pour être testée isolément.
     *
     * @param  array<int, ?string>  $avant
     * @param  array<int, ?string>  $apres
     */
    public function exigerValeursConservees(array $avant, array $apres): void
    {
        if ($avant === $apres) {
            return;
        }

        $ecarts = [];
        foreach (array_unique(array_merge(array_keys($avant), array_keys($apres))) as $id) {
            $a = array_key_exists($id, $avant) ? ($avant[$id] ?? 'NULL') : 'absent';
            $b = array_key_exists($id, $apres) ? ($apres[$id] ?? 'NULL') : 'absent';
            if ($a !== $b) {
                $ecarts[] = "article {$id} : {$a} → {$b}";
            }
        }
        if ($ecarts === []) {
            $ecarts[] = 'ordre des articles différent';
        }

        $this->nonVerifie(count($ecarts).' différence(s) de valeur : '.implode(' ; ', array_slice($ecarts, 0, 20)).(count($ecarts) > 20 ? ' ; …' : ''));
    }

    /**
     * Contrôles agrégés, pour le journal et le refus des valeurs négatives
     * (la preuve de conservation est la comparaison exacte ci-dessus).
     *
     * @return array{total: int, renseignees: int, negatives: int, somme: string}
     */
    private function statistiques(): array
    {
        $c = self::COLONNE;
        $l = DB::selectOne("SELECT COUNT(*) AS total, COUNT(`{$c}`) AS renseignees, COALESCE(SUM(`{$c}` < 0), 0) AS negatives,
            CAST(COALESCE(SUM(`{$c}`), 0) AS CHAR) AS somme FROM `".self::TABLE.'`');

        return [
            'total' => (int) $l->total,
            'renseignees' => (int) $l->renseignees,
            'negatives' => (int) $l->negatives,
            'somme' => (string) $l->somme,
        ];
    }

    private function nonVerifie(string $raison): never
    {
        throw new RuntimeException("GESTOK : alignement de articles.type_article_id NON VÉRIFIÉ après modification : {$raison}. "
            .'Ne pas lancer la migration H2e : analyser, et restaurer la sauvegarde si nécessaire.');
    }

    private function refuser(string $raison): never
    {
        throw new RuntimeException("GESTOK : alignement de articles.type_article_id refusé, aucune modification : {$raison}. "
            .'Analyser la structure et les données avant toute reprise ; ne pas lancer la migration H2e. Voir docs/PROCEDURE_MISE_A_JOUR_GESTOK.md.');
    }
};

<?php

namespace Tests\Feature\Stock;

use App\Models\MouvementStock;
use App\Models\TypeArticle;
use App\Support\ProtectionsBase;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Tests\Feature\Inventaire\OutilsInventaire;
use Tests\TestCase;

/**
 * Reprise de H2e après l'échec partiel constaté sur une base réelle (erreur
 * MySQL 3780) : `articles.type_article_id` en BIGINT SIGNÉ, créée hors des
 * migrations, incompatible avec `type_articles.id` (BIGINT UNSIGNED).
 *
 * - migration d'alignement 2026_12_17_000004 : colonne signée alignée, valeurs
 *   et NULL conservés ; aucune modification sur une base conforme ; refus
 *   explicite des valeurs négatives et des structures inattendues ; preuve de
 *   conservation EXACTE (comparaison article par article, === en PHP) qui
 *   détecte toute valeur ou tout NULL modifié ;
 * - garde exigerTypesCompatibles : H2e échoue AVANT toute modification ;
 * - reproduction de l'état réel (deux clés déjà en RESTRICT, troisième clé
 *   absente, déclencheurs historiques seuls), puis reprise complète.
 *
 * Vraies migrations (DatabaseMigrations) : les instructions DDL valident
 * implicitement toute transaction.
 */
class H2eAlignementTypeArticleTest extends TestCase
{
    use DatabaseMigrations;
    use OutilsInventaire;

    private const H2E = '2026_12_18_000001_proteger_les_mouvements_de_stock_en_base';

    private const ALIGNEMENT = '2026_12_17_000004_aligner_le_type_de_articles_type_article_id';

    private const JF = '2026_12_19_000001_creer_le_parametrage_des_jours_feries';

    private const HISTORIQUES = ['demandes_interdire_suppression_si_mouvements', 'mouvements_origine_immuable'];

    /** @var list<string> instructions SQL exécutées pendant la capture */
    private array $sql = [];

    private bool $capture = false;

    /** @var array{0: int, 1: ?int}|null modification injectée juste après l'ALTER TABLE d'alignement */
    private ?array $alteration = null;

    protected function setUp(): void
    {
        parent::setUp();
        DB::listen(function ($q) {
            if ($this->capture) {
                $this->sql[] = $q->sql;
            }
            // Simulation d'une altération des données pendant l'alignement :
            // exécutée juste après l'ALTER TABLE, avant la relecture des valeurs.
            if ($this->alteration !== null && stripos($q->sql, 'MODIFY `type_article_id` BIGINT UNSIGNED') !== false) {
                [$id, $valeur] = $this->alteration;
                $this->alteration = null;
                DB::table('articles')->where('id', $id)->update(['type_article_id' => $valeur]);
            }
        });
    }

    protected function tearDown(): void
    {
        while (DB::transactionLevel() > 0) {
            DB::rollBack();
        }
        parent::tearDown();
    }

    /* ------------------------------------------------------------------
     | Outils
     * ------------------------------------------------------------------ */

    private function chemin(string $migration): string
    {
        return 'database/migrations/'.$migration.'.php';
    }

    private function enregistree(string $migration): bool
    {
        return DB::table('migrations')->where('migration', $migration)->exists();
    }

    /** Retour arrière ciblé d'une migration du dernier lot (procédure § 4 bis). */
    private function oublier(string $migration): void
    {
        $this->assertSame(0, Artisan::call('migrate:rollback', ['--path' => $this->chemin($migration)]));
        $this->assertFalse($this->enregistree($migration));
    }

    private function migrer(string $migration): int
    {
        return Artisan::call('migrate', ['--path' => $this->chemin($migration), '--force' => true]);
    }

    /** @return list<string> instructions de définition de schéma capturées */
    private function ddl(): array
    {
        return array_values(array_filter($this->sql, fn ($s) => preg_match('/^\s*(alter|create|drop|rename|truncate)\b/i', $s) === 1));
    }

    /** Exécute $f en capturant les instructions SQL. */
    private function capturer(callable $f): mixed
    {
        $this->sql = [];
        $this->capture = true;
        try {
            return $f();
        } finally {
            $this->capture = false;
        }
    }

    /** @return array{type: ?string, nullable: ?string, defaut: mixed} */
    private function colonne(): array
    {
        $c = DB::table('information_schema.COLUMNS')->where('TABLE_SCHEMA', DB::connection()->getDatabaseName())
            ->where('TABLE_NAME', 'articles')->where('COLUMN_NAME', 'type_article_id')->first(['IS_NULLABLE', 'COLUMN_DEFAULT']);

        return [
            'type' => ProtectionsBase::typeColonne('articles', 'type_article_id'),
            'nullable' => $c?->IS_NULLABLE,
            'defaut' => $c === null || $c->COLUMN_DEFAULT === null || strtoupper((string) $c->COLUMN_DEFAULT) === 'NULL' ? null : $c->COLUMN_DEFAULT,
        ];
    }

    /** @return array<string, string> « table.colonne » => règle ON DELETE ('' si la clé est absente) */
    private function regles(): array
    {
        $regles = [];
        foreach (ProtectionsBase::CLES_RESTRICT as [$table, $colonne, $reference]) {
            $regles["{$table}.{$colonne}"] = (string) DB::table('information_schema.KEY_COLUMN_USAGE as k')
                ->join('information_schema.REFERENTIAL_CONSTRAINTS as r', fn ($j) => $j->on('r.CONSTRAINT_SCHEMA', '=', 'k.CONSTRAINT_SCHEMA')->on('r.CONSTRAINT_NAME', '=', 'k.CONSTRAINT_NAME'))
                ->where('k.TABLE_SCHEMA', DB::connection()->getDatabaseName())->where('k.TABLE_NAME', $table)->where('k.COLUMN_NAME', $colonne)
                ->where('k.REFERENCED_TABLE_NAME', $reference)->value('r.DELETE_RULE');
        }

        return $regles;
    }

    /** @return array<string, array{definer: string, corps: string, cree: string}> */
    private function declencheurs(): array
    {
        return DB::table('information_schema.TRIGGERS')->where('TRIGGER_SCHEMA', DB::connection()->getDatabaseName())
            ->orderBy('TRIGGER_NAME')->get(['TRIGGER_NAME', 'DEFINER', 'ACTION_STATEMENT', 'CREATED'])
            ->mapWithKeys(fn ($d) => [$d->TRIGGER_NAME => ['definer' => (string) $d->DEFINER, 'corps' => (string) $d->ACTION_STATEMENT, 'cree' => (string) $d->CREATED]])
            ->all();
    }

    /** @return array<int, ?int> identifiant d'article => type_article_id */
    private function typesDesArticles(): array
    {
        return DB::table('articles')->orderBy('id')->pluck('type_article_id', 'id')
            ->map(fn ($v) => $v === null ? null : (int) $v)->all();
    }

    private function poserCle(string $table, string $colonne, string $reference, string $nom, string $regle): void
    {
        DB::statement("ALTER TABLE {$table} DROP FOREIGN KEY {$nom}");
        DB::statement("ALTER TABLE {$table} ADD CONSTRAINT {$nom} FOREIGN KEY ({$colonne}) REFERENCES {$reference} (id) ON DELETE {$regle}");
    }

    /**
     * État de la base réelle AVANT la première exécution de H2e : migrations
     * d'alignement et H2e non enregistrées, clés en CASCADE, clé vers
     * `type_articles` absente, colonne en BIGINT SIGNÉ.
     */
    private function etatAvantH2eAvecColonneSignee(): void
    {
        $this->oublier(self::H2E);
        $this->oublier(self::ALIGNEMENT);
        DB::statement('ALTER TABLE articles DROP FOREIGN KEY articles_type_article_id_foreign');
        DB::statement('ALTER TABLE articles MODIFY type_article_id BIGINT NULL DEFAULT NULL');
        $this->assertSame(['type' => 'bigint', 'nullable' => 'YES', 'defaut' => null], $this->colonne());
    }

    /**
     * Données : trois types, quatre articles (dont un sans type) et des
     * mouvements. Retourne les articles.
     *
     * @return array<int, \App\Models\Article>
     */
    private function donnees(): array
    {
        $this->preparerInventaire();
        $types = TypeArticle::factory()->count(3)->create();
        $articles = [$this->article('Ramette', 10), $this->article('Stylo', 20), $this->article('Agrafeuse', 5), $this->article('Classeur', 8)];
        foreach ([0 => $types[0]->id, 1 => $types[1]->id, 2 => null, 3 => $types[2]->id] as $i => $type) {
            DB::table('articles')->where('id', $articles[$i]->id)->update(['type_article_id' => $type]);
        }
        $this->entree($articles[0], 5, 100);
        $this->sortie($articles[1], 3);

        return $articles;
    }

    private function mouvements(): array
    {
        return DB::table('mouvement_stocks')->orderBy('id')->get()->map(fn ($l) => (array) $l)->all();
    }

    /* ------------------------------------------------------------------
     | Migration d'alignement
     * ------------------------------------------------------------------ */

    public function test_alignement_d_une_colonne_signee_avec_valeurs_et_null(): void
    {
        $this->donnees();
        $this->etatAvantH2eAvecColonneSignee();
        $types = $this->typesDesArticles();
        $this->assertSame(1, count(array_filter($types, fn ($v) => $v === null)), 'Un article sans type (NULL).');
        $mouvements = $this->mouvements();

        Log::spy();
        $this->assertSame(0, $this->migrer(self::ALIGNEMENT));

        $this->assertTrue($this->enregistree(self::ALIGNEMENT));
        $this->assertSame(['type' => 'bigint unsigned', 'nullable' => 'YES', 'defaut' => null], $this->colonne());
        $this->assertSame($types, $this->typesDesArticles(), 'Toutes les valeurs, NULL compris, sont conservées.');
        $this->assertSame($mouvements, $this->mouvements());
        Log::shouldHaveReceived('info')->withArgs(fn ($message, $contexte = []) => str_contains($message, 'articles.type_article_id aligné de BIGINT')
            && str_contains($message, 'vers BIGINT UNSIGNED NULL DEFAULT NULL')
            && $contexte['articles'] === 4 && $contexte['valeurs_renseignees'] === 3 && $contexte['valeurs_null'] === 1
            && str_contains($contexte['verification'], 'comparaison exacte, article par article')
            && ! array_key_exists('empreinte', $contexte))->once();

        // La migration H2e aboutit ensuite.
        $this->assertSame(0, $this->migrer(self::H2E));
        $this->assertTrue(ProtectionsBase::conformes());
        $this->assertSame($types, $this->typesDesArticles());
    }

    public function test_aucune_modification_si_la_colonne_est_deja_conforme(): void
    {
        // Base neuve : la colonne est déjà en BIGINT UNSIGNED NULL (et H2e appliquée).
        $this->oublier(self::ALIGNEMENT);
        $avant = $this->colonne();
        $this->assertSame(['type' => 'bigint unsigned', 'nullable' => 'YES', 'defaut' => null], $avant);
        $regles = $this->regles();

        Log::spy();
        $code = $this->capturer(fn () => $this->migrer(self::ALIGNEMENT));

        $this->assertSame(0, $code);
        $this->assertTrue($this->enregistree(self::ALIGNEMENT));
        $this->assertSame([], $this->ddl(), 'Aucune instruction de schéma sur une base conforme.');
        $this->assertSame($avant, $this->colonne());
        $this->assertSame($regles, $this->regles());
        Log::shouldHaveReceived('info')->withArgs(fn ($message) => str_contains($message, 'déjà conforme') && str_contains($message, 'aucune modification'))->once();
    }

    public function test_refus_des_valeurs_negatives_sans_aucune_modification(): void
    {
        $articles = $this->donnees();
        $this->etatAvantH2eAvecColonneSignee();
        DB::table('articles')->where('id', $articles[2]->id)->update(['type_article_id' => -3]);
        $types = $this->typesDesArticles();

        try {
            $this->capturer(fn () => $this->migrer(self::ALIGNEMENT));
            $this->fail('L’alignement devait être refusé.');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('alignement de articles.type_article_id refusé, aucune modification', $e->getMessage());
            $this->assertStringContainsString("1 article(s) avec un type_article_id négatif (identifiants : {$articles[2]->id})", $e->getMessage());
        }

        $this->assertSame([], $this->ddl());
        $this->assertFalse($this->enregistree(self::ALIGNEMENT));
        $this->assertSame('bigint', $this->colonne()['type']);
        $this->assertSame($types, $this->typesDesArticles(), 'La valeur négative n’est pas corrigée automatiquement.');
    }

    public function test_refus_des_structures_inattendues_sans_aucune_modification(): void
    {
        $this->oublier(self::H2E);
        $this->oublier(self::ALIGNEMENT);
        DB::statement('ALTER TABLE articles DROP FOREIGN KEY articles_type_article_id_foreign');

        $cas = [
            'type non entier' => ['ALTER TABLE articles MODIFY type_article_id VARCHAR(20) NULL', 'inattendu (entier attendu)', null],
            'NULL interdit' => ['ALTER TABLE articles MODIFY type_article_id BIGINT NOT NULL DEFAULT 0', 'sans NULL autorisé ou avec une valeur par défaut non nulle', null],
            'valeur par défaut non nulle' => ['ALTER TABLE articles MODIFY type_article_id BIGINT NULL DEFAULT 1', 'sans NULL autorisé ou avec une valeur par défaut non nulle', null],
            'type référencé non conforme' => ['ALTER TABLE articles MODIFY type_article_id BIGINT NULL DEFAULT NULL', 'type_articles.id n’est pas en BIGINT UNSIGNED', 'ALTER TABLE type_articles MODIFY id INT UNSIGNED NOT NULL AUTO_INCREMENT'],
        ];
        foreach ($cas as $libelle => [$structure, $attendu, $autre]) {
            DB::statement($structure);
            if ($autre !== null) {
                DB::statement($autre);
            }
            $avant = $this->colonne();
            try {
                $this->capturer(fn () => $this->migrer(self::ALIGNEMENT));
                $this->fail("Cas « {$libelle} » : l’alignement devait être refusé.");
            } catch (RuntimeException $e) {
                $this->assertStringContainsString('refusé, aucune modification', $e->getMessage(), $libelle);
                $this->assertStringContainsString($attendu, $e->getMessage(), $libelle);
            }
            $this->assertSame([], $this->ddl(), $libelle);
            $this->assertSame($avant, $this->colonne(), $libelle);
            $this->assertFalse($this->enregistree(self::ALIGNEMENT), $libelle);
        }
        DB::statement('ALTER TABLE type_articles MODIFY id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT');

        // Clé étrangère déjà portée par une colonne non conforme (INT UNSIGNED vers une autre table).
        DB::statement('CREATE TABLE gestok_reference_test (id INT UNSIGNED NOT NULL PRIMARY KEY) ENGINE=InnoDB');
        DB::statement('ALTER TABLE articles MODIFY type_article_id INT UNSIGNED NULL DEFAULT NULL');
        DB::statement('ALTER TABLE articles ADD CONSTRAINT gestok_fk_test FOREIGN KEY (type_article_id) REFERENCES gestok_reference_test (id)');
        try {
            $this->capturer(fn () => $this->migrer(self::ALIGNEMENT));
            $this->fail('L’alignement devait être refusé (clé étrangère existante).');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('clé(s) étrangère(s) déjà portée(s) par la colonne (gestok_fk_test)', $e->getMessage());
        }
        $this->assertSame([], $this->ddl());
        $this->assertSame('int unsigned', $this->colonne()['type']);
        DB::statement('ALTER TABLE articles DROP FOREIGN KEY gestok_fk_test');
        DB::statement('DROP TABLE gestok_reference_test');

        // Colonne absente.
        DB::statement('ALTER TABLE articles DROP COLUMN type_article_id');
        try {
            $this->capturer(fn () => $this->migrer(self::ALIGNEMENT));
            $this->fail('L’alignement devait être refusé (colonne absente).');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('colonne articles.type_article_id absente', $e->getMessage());
        }
        $this->assertSame([], $this->ddl());
        $this->assertFalse($this->enregistree(self::ALIGNEMENT));
    }

    public function test_la_comparaison_exacte_detecte_toute_difference_de_valeur_ou_de_null(): void
    {
        $migration = require base_path($this->chemin(self::ALIGNEMENT));
        $avant = [3 => '1', 5 => null, 8 => '4'];

        // Identique : aucune exception.
        $migration->exigerValeursConservees($avant, [3 => '1', 5 => null, 8 => '4']);

        $cas = [
            'valeur modifiée' => [[3 => '2', 5 => null, 8 => '4'], 'article 3 : 1 → 2'],
            'NULL devenu valeur' => [[3 => '1', 5 => '0', 8 => '4'], 'article 5 : NULL → 0'],
            'valeur devenue NULL' => [[3 => '1', 5 => null, 8 => null], 'article 8 : 4 → NULL'],
            'ligne perdue' => [[3 => '1', 5 => null], 'article 8 : 4 → absent'],
            'ligne ajoutée' => [[3 => '1', 5 => null, 8 => '4', 9 => '2'], 'article 9 : absent → 2'],
            'valeurs échangées (même somme, même nombre)' => [[3 => '4', 5 => null, 8 => '1'], '2 différence(s) de valeur : article 3 : 1 → 4 ; article 8 : 4 → 1'],
            'NULL déplacé (même somme, même nombre)' => [[3 => null, 5 => '1', 8 => '4'], '2 différence(s) de valeur : article 3 : 1 → NULL ; article 5 : NULL → 1'],
            'ordre différent' => [[8 => '4', 3 => '1', 5 => null], 'ordre des articles différent'],
        ];
        foreach ($cas as $libelle => [$apres, $attendu]) {
            try {
                $migration->exigerValeursConservees($avant, $apres);
                $this->fail("Cas « {$libelle} » : la différence devait être détectée.");
            } catch (RuntimeException $e) {
                $this->assertStringContainsString('NON VÉRIFIÉ après modification', $e->getMessage(), $libelle);
                $this->assertStringContainsString($attendu, $e->getMessage(), $libelle);
            }
        }
    }

    public function test_une_alteration_des_donnees_pendant_l_alignement_interrompt_la_migration(): void
    {
        $articles = $this->donnees();
        $this->etatAvantH2eAvecColonneSignee();
        $types = $this->typesDesArticles();
        $type0 = $types[$articles[0]->id];
        $type3 = $types[$articles[3]->id];
        $this->assertNull($types[$articles[2]->id]);

        $cas = [
            'valeur modifiée' => [$articles[0]->id, $type3, "article {$articles[0]->id} : {$type0} → {$type3}"],
            'NULL devenu valeur' => [$articles[2]->id, $type0, "article {$articles[2]->id} : NULL → {$type0}"],
            'valeur devenue NULL' => [$articles[3]->id, null, "article {$articles[3]->id} : {$type3} → NULL"],
        ];
        foreach ($cas as $libelle => [$id, $valeur, $attendu]) {
            $this->alteration = [$id, $valeur];
            try {
                $this->migrer(self::ALIGNEMENT);
                $this->fail("Cas « {$libelle} » : l’altération devait être détectée.");
            } catch (RuntimeException $e) {
                $this->assertStringContainsString('NON VÉRIFIÉ après modification : 1 différence(s) de valeur : '.$attendu, $e->getMessage(), $libelle);
                $this->assertStringContainsString('Ne pas lancer la migration H2e', $e->getMessage(), $libelle);
            }
            $this->assertNull($this->alteration, "Cas « {$libelle} » : l’altération a bien été injectée après l’ALTER TABLE.");
            $this->assertFalse($this->enregistree(self::ALIGNEMENT), $libelle);

            // Remise en état pour le cas suivant : valeurs d'origine, colonne signée.
            foreach ($types as $articleId => $type) {
                DB::table('articles')->where('id', $articleId)->update(['type_article_id' => $type]);
            }
            DB::statement('ALTER TABLE articles MODIFY type_article_id BIGINT NULL DEFAULT NULL');
            $this->assertSame($types, $this->typesDesArticles());
        }

        // Sans altération, la même migration aboutit et conserve les valeurs.
        $this->assertSame(0, $this->migrer(self::ALIGNEMENT));
        $this->assertSame($types, $this->typesDesArticles());
    }

    /* ------------------------------------------------------------------
     | Garde H2e
     * ------------------------------------------------------------------ */

    public function test_h2e_echoue_avant_toute_modification_si_les_types_sont_incompatibles(): void
    {
        $this->donnees();
        $this->etatAvantH2eAvecColonneSignee();
        $regles = ['mouvement_stocks.article_id' => 'CASCADE', 'articles.categorie_id' => 'CASCADE', 'articles.type_article_id' => ''];
        $this->assertSame($regles, $this->regles());
        $declencheurs = $this->declencheurs();
        $incompatibilite = 'articles.type_article_id (bigint) incompatible avec type_articles.id (bigint unsigned)';

        try {
            $this->capturer(fn () => $this->migrer(self::H2E));
            $this->fail('La migration H2e devait s’interrompre sur l’incompatibilité de types.');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('types incompatibles entre colonnes liées, aucune contrainte modifiée', $e->getMessage());
            $this->assertStringContainsString($incompatibilite, $e->getMessage());
            $this->assertStringContainsString('2026_12_17_000004_aligner_le_type_de_articles_type_article_id', $e->getMessage());
        }

        // Rien n'a été modifié : ni clé, ni déclencheur, ni colonne.
        $this->assertSame([], $this->ddl(), 'Aucune instruction de schéma avant la garde.');
        $this->assertSame($regles, $this->regles());
        $this->assertSame($declencheurs, $this->declencheurs());
        $this->assertSame(self::HISTORIQUES, array_keys($this->declencheurs()));
        $this->assertFalse($this->enregistree(self::H2E));
        $this->assertSame('bigint', $this->colonne()['type']);

        // Appel direct : même refus ; vérification : incompatibilité signalée.
        $this->assertThrows(fn () => ProtectionsBase::appliquerRestrict(), RuntimeException::class, $incompatibilite);
        $this->assertSame($regles, $this->regles());
        $this->assertSame([$incompatibilite], ProtectionsBase::incompatibilitesDeTypes());
        $this->artisan('gestok:verifier-protections-base')
            ->expectsOutputToContain("[ANOMALIE] Clé étrangère articles.type_article_id → type_articles : ABSENTE ; types incompatibles : {$incompatibilite}")
            ->assertExitCode(1)->run();
    }

    /* ------------------------------------------------------------------
     | Reproduction de l'état réel, puis reprise
     * ------------------------------------------------------------------ */

    public function test_reprise_depuis_l_etat_partiel_constate_sur_la_base_reelle(): void
    {
        $articles = $this->donnees();
        $this->etatAvantH2eAvecColonneSignee();
        // Effet de la première exécution interrompue : clés 1 et 2 déjà passées en RESTRICT.
        $this->poserCle('mouvement_stocks', 'article_id', 'articles', 'mouvement_stocks_article_id_foreign', 'RESTRICT');
        $this->poserCle('articles', 'categorie_id', 'categories', 'articles_categorie_id_foreign', 'RESTRICT');

        // État constaté : types, clés, déclencheurs, migrations.
        $this->assertSame('bigint', ProtectionsBase::typeColonne('articles', 'type_article_id'));
        $this->assertSame('bigint unsigned', ProtectionsBase::typeColonne('type_articles', 'id'));
        $this->assertSame('bigint unsigned', ProtectionsBase::typeColonne('articles', 'categorie_id'));
        $this->assertSame('bigint unsigned', ProtectionsBase::typeColonne('mouvement_stocks', 'article_id'));
        $this->assertSame(['mouvement_stocks.article_id' => 'RESTRICT', 'articles.categorie_id' => 'RESTRICT', 'articles.type_article_id' => ''], $this->regles());
        $historiques = $this->declencheurs();
        $this->assertSame(self::HISTORIQUES, array_keys($historiques));
        $this->assertFalse($this->enregistree(self::H2E));
        $this->assertFalse($this->enregistree(self::ALIGNEMENT));
        $this->assertTrue($this->enregistree(self::JF), 'La migration JF reste enregistrée ; elle n’est pas rejouée.');
        $this->assertSame([], ProtectionsBase::referencesOrphelines());
        $this->artisan('gestok:verifier-protections-base')
            ->expectsOutputToContain('[OK] Déclencheur demandes_interdire_suppression_si_mouvements (anomalie_d)')
            ->expectsOutputToContain('[OK] Déclencheur mouvements_origine_immuable (anomalie_d)')
            ->expectsOutputToContain('[ANOMALIE] Déclencheur mouvements_modification_interdite (h2e) : ABSENT')
            ->expectsOutputToContain('[ANOMALIE] Déclencheur mouvements_suppression_interdite (h2e) : ABSENT')
            ->expectsOutputToContain('[ANOMALIE] Clé étrangère articles.type_article_id → type_articles : ABSENTE ; types incompatibles')
            ->assertExitCode(1)->run();

        $types = $this->typesDesArticles();
        $mouvements = $this->mouvements();
        $lotJf = (int) DB::table('migrations')->where('migration', self::JF)->value('batch');

        // Reprise, dans l'ordre de la procédure : alignement seul, puis H2e seule.
        $this->capturer(function () {
            $this->assertSame(0, $this->migrer(self::ALIGNEMENT));
            $this->assertSame(0, $this->migrer(self::H2E));
        });

        // Deux lots distincts, postérieurs au lot JF.
        $lotAlignement = (int) DB::table('migrations')->where('migration', self::ALIGNEMENT)->value('batch');
        $lotH2e = (int) DB::table('migrations')->where('migration', self::H2E)->value('batch');
        $this->assertSame([$lotJf + 1, $lotJf + 2], [$lotAlignement, $lotH2e]);

        // Colonne alignée, données conservées.
        $this->assertSame(['type' => 'bigint unsigned', 'nullable' => 'YES', 'defaut' => null], $this->colonne());
        $this->assertSame($types, $this->typesDesArticles());
        $this->assertSame($mouvements, $this->mouvements());

        // Trois clés en RESTRICT ; les deux premières n'ont pas été retouchées.
        $this->assertSame(['mouvement_stocks.article_id' => 'RESTRICT', 'articles.categorie_id' => 'RESTRICT', 'articles.type_article_id' => 'RESTRICT'], $this->regles());
        $alter = array_values(array_filter($this->ddl(), fn ($s) => preg_match('/^\s*alter table/i', $s) === 1));
        $this->assertCount(2, $alter, implode("\n", $alter));
        $this->assertStringContainsStringIgnoringCase('modify `type_article_id` bigint unsigned null default null', $alter[0]);
        $this->assertStringContainsString('articles_type_article_id_foreign', $alter[1]);
        $this->assertStringContainsStringIgnoringCase('on delete restrict', $alter[1]);

        // Déclencheurs historiques conservés tels quels (jamais supprimés ni recréés).
        $apres = $this->declencheurs();
        $this->assertSame($historiques, array_intersect_key($apres, $historiques));
        foreach (self::HISTORIQUES as $nom) {
            foreach ($this->ddl() as $s) {
                $this->assertStringNotContainsString($nom, $s, "Le déclencheur historique {$nom} n’est pas touché.");
            }
        }

        // Déclencheurs H2e créés, propriétaire : le compte de migration.
        $courant = str_replace(['`', "'"], '', (string) DB::selectOne('SELECT CURRENT_USER() AS u')->u);
        // Ordre alphabétique (declencheurs() trie par nom).
        $this->assertSame(['demandes_interdire_suppression_si_mouvements', 'mouvements_modification_interdite', 'mouvements_origine_immuable', 'mouvements_suppression_interdite'], array_keys($apres));
        $this->assertSame($courant, str_replace(['`', "'"], '', $apres['mouvements_modification_interdite']['definer']));
        $this->assertSame($courant, str_replace(['`', "'"], '', $apres['mouvements_suppression_interdite']['definer']));

        // Conformité complète et protections effectives.
        $this->assertTrue(ProtectionsBase::conformes());
        $this->assertSame([], ProtectionsBase::incompatibilitesDeTypes());
        $this->artisan('gestok:verifier-protections-base')->assertExitCode(0)->run();
        $m = MouvementStock::query()->orderBy('id')->firstOrFail();
        $this->assertThrows(fn () => DB::table('mouvement_stocks')->where('id', $m->id)->update(['quantite' => 99]), QueryException::class, 'immuable');
        $this->assertThrows(fn () => DB::table('mouvement_stocks')->where('id', $m->id)->delete(), QueryException::class, 'suppression interdite');
        $this->assertThrows(fn () => DB::table('type_articles')->where('id', $types[$articles[0]->id])->delete(), QueryException::class, '1451');
        $this->assertSame($mouvements, $this->mouvements());
    }
}

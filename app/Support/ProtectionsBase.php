<?php

namespace App\Support;

use Illuminate\Database\QueryException;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;

/**
 * Protections EN BASE (MySQL et MariaDB), en complément des gardes
 * applicatives (H2c : RegistreStock ; H2d : gardes Eloquent).
 *
 * Déclencheurs, par groupe (chaque migration ne crée et ne supprime que le
 * sien) :
 * - groupe « anomalie_d » (migration 2026_11_30_000002, historique) :
 *   - `demandes_interdire_suppression_si_mouvements` : refuse la suppression
 *     physique d'une demande à l'origine d'un mouvement de stock ;
 *   - `mouvements_origine_immuable` : refuse la modification d'une origine
 *     déjà enregistrée ;
 * - groupe « h2e » (migration 2026_12_18_000001, M-1) :
 *   - `mouvements_modification_interdite` (BEFORE UPDATE) : refuse TOUTE
 *     modification d'un mouvement, quelle que soit la colonne ;
 *   - `mouvements_suppression_interdite` (BEFORE DELETE) : refuse toute
 *     suppression d'un mouvement.
 *
 * Clés étrangères en RESTRICT (H2e, M-2) : `mouvement_stocks.article_id`,
 * `articles.categorie_id`, `articles.type_article_id`. Les suppressions en
 * cascade n'exécutent pas les déclencheurs : sans M-2, la suppression d'un
 * article (ou de sa catégorie, ou de son type) effacerait ses mouvements.
 * Les types des colonnes liées sont contrôlés avant toute modification
 * (exigerTypesCompatibles) : une incompatibilité interrompt la migration sans
 * qu'aucune clé ait été touchée.
 *
 * Limites (documentées) :
 * - créer un déclencheur exige le privilège TRIGGER ; avec la journalisation
 *   binaire active (défaut de MySQL 8), il faut en plus SUPER (ou
 *   l'équivalent MariaDB), ou `log_bin_trust_function_creators = 1`.
 *   GESTOK ne modifie jamais ces réglages ni les privilèges ;
 * - les déclencheurs s'exécutent avec les droits de leur propriétaire
 *   (DEFINER, le compte qui les a créés) : ce compte doit être durable ;
 * - TRUNCATE et les cascades SQL n'exécutent pas les déclencheurs ;
 * - restent hors périmètre : `article_commande.article_id`,
 *   `article_demande.article_id` (CASCADE) et `mouvement_stocks.user_id`
 *   (SET NULL, couvert par la règle applicative Q9).
 */
class ProtectionsBase
{
    public const GROUPE_ANOMALIE_D = 'anomalie_d';

    public const GROUPE_H2E = 'h2e';

    /** Versions minimales : plusieurs déclencheurs sur le même moment et le même événement. */
    public const VERSION_MINIMALE_MYSQL = '5.7.2';

    public const VERSION_MINIMALE_MARIADB = '10.2.3';

    /** Déclencheurs obligatoires : nom => [groupe, table, moment, événement]. */
    public const DEFINITIONS = [
        'demandes_interdire_suppression_si_mouvements' => [self::GROUPE_ANOMALIE_D, 'demandes', 'BEFORE', 'DELETE'],
        'mouvements_origine_immuable' => [self::GROUPE_ANOMALIE_D, 'mouvement_stocks', 'BEFORE', 'UPDATE'],
        'mouvements_modification_interdite' => [self::GROUPE_H2E, 'mouvement_stocks', 'BEFORE', 'UPDATE'],
        'mouvements_suppression_interdite' => [self::GROUPE_H2E, 'mouvement_stocks', 'BEFORE', 'DELETE'],
    ];

    /** Compatibilité (commande, tableau de bord, tests) : nom => table, tous groupes. */
    public const DECLENCHEURS = [
        'demandes_interdire_suppression_si_mouvements' => 'demandes',
        'mouvements_origine_immuable' => 'mouvement_stocks',
        'mouvements_modification_interdite' => 'mouvement_stocks',
        'mouvements_suppression_interdite' => 'mouvement_stocks',
    ];

    /** Clés étrangères en RESTRICT (M-2) : nom standard => [table, colonne, table référencée]. */
    public const CLES_RESTRICT = [
        'mouvement_stocks_article_id_foreign' => ['mouvement_stocks', 'article_id', 'articles'],
        'articles_categorie_id_foreign' => ['articles', 'categorie_id', 'categories'],
        'articles_type_article_id_foreign' => ['articles', 'type_article_id', 'type_articles'],
    ];

    /** Règles de suppression acceptées (InnoDB : RESTRICT et NO ACTION sont équivalents). */
    public const REGLES_RESTRICT = ['RESTRICT', 'NO ACTION'];

    /** Corps exacts des déclencheurs (comparés, espaces normalisés, par la vérification). */
    private const CORPS = [
        'demandes_interdire_suppression_si_mouvements' => <<<'SQL'
BEGIN
    IF EXISTS (
        SELECT 1 FROM mouvement_stocks m
        WHERE (m.source_type = 'DEMANDE' AND m.source_id = OLD.id)
           OR (m.source_type IS NULL AND m.type = 'SORTIE' AND m.motif = CONCAT('Livraison demande N° ', OLD.id))
    ) THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'GESTOK : demande a l''origine de mouvements de stock, suppression interdite.';
    END IF;
END
SQL,
        'mouvements_origine_immuable' => <<<'SQL'
BEGIN
    IF (OLD.source_type IS NOT NULL AND NOT (NEW.source_type <=> OLD.source_type))
       OR (OLD.source_id IS NOT NULL AND NOT (NEW.source_id <=> OLD.source_id))
       OR (OLD.reference_source IS NOT NULL AND NOT (NEW.reference_source <=> OLD.reference_source)) THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'GESTOK : l''origine d''un mouvement de stock est immuable.';
    END IF;
END
SQL,
        'mouvements_modification_interdite' => <<<'SQL'
BEGIN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'GESTOK : un mouvement de stock est immuable, modification interdite.';
END
SQL,
        'mouvements_suppression_interdite' => <<<'SQL'
BEGIN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'GESTOK : un mouvement de stock est immuable, suppression interdite.';
END
SQL,
    ];

    /* ------------------------------------------------------------------
     | Déclencheurs
     * ------------------------------------------------------------------ */

    /** @return list<string> noms des déclencheurs d'un groupe */
    public static function declencheurs(string $groupe): array
    {
        return array_keys(array_filter(self::DEFINITIONS, fn ($d) => $d[0] === $groupe));
    }

    /**
     * (Re)crée les déclencheurs d'un groupe, et de lui seul. Une erreur SQL
     * (privilèges) remonte telle quelle : c'est à l'appelant de décider.
     * Groupe par défaut : « anomalie_d » (comportement historique).
     */
    public static function creer(string $groupe = self::GROUPE_ANOMALIE_D): void
    {
        self::supprimer($groupe);
        foreach (self::declencheurs($groupe) as $nom) {
            DB::unprepared(self::instructionCreation($nom));
        }
    }

    /** Supprime les déclencheurs d'un groupe, et de lui seul. */
    public static function supprimer(string $groupe = self::GROUPE_ANOMALIE_D): void
    {
        foreach (self::declencheurs($groupe) as $nom) {
            DB::unprepared("DROP TRIGGER IF EXISTS {$nom}");
        }
    }

    /**
     * Installation STRICTE (migration H2e) : le groupe historique est
     * (re)créé s'il est absent ou non conforme, puis le groupe H2e est créé.
     * Tout échec est une exception explicite (jamais un simple avertissement),
     * avec l'état de la journalisation binaire et la condition manquante.
     */
    public static function installerDeclencheursObligatoires(): void
    {
        $historiques = array_filter(self::verifierDeclencheurs(), fn ($c) => self::groupeDuControle($c) === self::GROUPE_ANOMALIE_D);
        if (in_array(false, array_column($historiques, 'conforme'), true)) {
            self::creerStrictement(self::GROUPE_ANOMALIE_D);
        }
        self::creerStrictement(self::GROUPE_H2E);

        // Propriétaire : les déclencheurs H2e viennent d'être créés par le compte courant.
        $courant = (string) DB::selectOne('SELECT CURRENT_USER() AS u')->u;
        foreach (self::lireDeclencheurs(self::declencheurs(self::GROUPE_H2E)) as $nom => $d) {
            if (strcasecmp(self::compteNormalise($d->DEFINER), self::compteNormalise($courant)) !== 0) {
                throw new RuntimeException("GESTOK H2e : le déclencheur {$nom} a pour propriétaire {$d->DEFINER}, et non le compte de migration {$courant}.");
            }
        }
    }

    private static function creerStrictement(string $groupe): void
    {
        try {
            self::creer($groupe);
        } catch (QueryException $e) {
            throw new RuntimeException(self::explicationEchecCreation($groupe, $e), 0, $e);
        }
    }

    private static function explicationEchecCreation(string $groupe, QueryException $e): string
    {
        $moteur = self::moteur();

        return "GESTOK H2e : impossible de créer les déclencheurs obligatoires du groupe « {$groupe} » ({$moteur['nom']} {$moteur['version']}, "
            ."log_bin = {$moteur['log_bin']}, log_bin_trust_function_creators = {$moteur['log_bin_trust_function_creators']}). "
            .'Le compte de migration doit disposer du privilège TRIGGER sur la base ; si la journalisation binaire est active et '
            .'log_bin_trust_function_creators vaut 0, il lui faut aussi SUPER (MySQL) ou le privilège équivalent (MariaDB), ou bien '
            .'l’administrateur doit positionner log_bin_trust_function_creators = 1 le temps de la migration. GESTOK ne modifie ni ces '
            .'réglages ni les privilèges. Voir docs/PROCEDURE_MISE_A_JOUR_GESTOK.md. Erreur du serveur : '.$e->getMessage();
    }

    private static function instructionCreation(string $nom): string
    {
        [, $table, $moment, $evenement] = self::DEFINITIONS[$nom];

        return "CREATE TRIGGER {$nom} {$moment} {$evenement} ON {$table}\nFOR EACH ROW\n".self::CORPS[$nom];
    }

    /** @return array<string, bool> déclencheur obligatoire => présent dans la base courante */
    public static function etat(): array
    {
        $presents = DB::table('information_schema.TRIGGERS')
            ->where('TRIGGER_SCHEMA', DB::connection()->getDatabaseName())
            ->whereIn('TRIGGER_NAME', array_keys(self::DECLENCHEURS))
            ->pluck('TRIGGER_NAME')->all();

        $etat = [];
        foreach (array_keys(self::DECLENCHEURS) as $nom) {
            $etat[$nom] = in_array($nom, $presents, true);
        }

        return $etat;
    }

    /* ------------------------------------------------------------------
     | Clés étrangères (M-2)
     * ------------------------------------------------------------------ */

    /**
     * Références orphelines qui empêcheraient la pose des contraintes
     * (lecture seule ; jamais corrigées automatiquement).
     *
     * @return array<string, array{nombre: int, exemples: list<int>, requete: string}>
     */
    public static function referencesOrphelines(): array
    {
        $controles = [
            'mouvements dont l’article n’existe pas' => 'SELECT m.id FROM mouvement_stocks m LEFT JOIN articles a ON a.id = m.article_id WHERE a.id IS NULL',
            'articles dont la catégorie n’existe pas' => 'SELECT x.id FROM articles x LEFT JOIN categories c ON c.id = x.categorie_id WHERE c.id IS NULL',
            'articles dont le type n’existe pas' => 'SELECT x.id FROM articles x LEFT JOIN type_articles t ON t.id = x.type_article_id WHERE x.type_article_id IS NOT NULL AND t.id IS NULL',
        ];
        $orphelines = [];
        foreach ($controles as $libelle => $requete) {
            $ids = array_map(fn ($l) => (int) $l->id, DB::select($requete.' ORDER BY 1'));
            if ($ids !== []) {
                $orphelines[$libelle] = ['nombre' => count($ids), 'exemples' => array_slice($ids, 0, 20), 'requete' => $requete];
            }
        }

        return $orphelines;
    }

    /** Interrompt (exception) si des références orphelines existent, avec leur diagnostic. */
    public static function exigerAucuneReferenceOrpheline(): void
    {
        $orphelines = self::referencesOrphelines();
        if ($orphelines === []) {
            return;
        }
        $details = [];
        foreach ($orphelines as $libelle => $o) {
            $details[] = "{$o['nombre']} {$libelle} (identifiants : ".implode(', ', $o['exemples']).($o['nombre'] > 20 ? ', …' : '').") ; requête : {$o['requete']}";
        }

        throw new RuntimeException('GESTOK H2e : références orphelines détectées, aucune contrainte modifiée. Elles ne sont jamais '
            .'corrigées automatiquement : les analyser et les traiter avant de relancer la migration. '.implode(' | ', $details));
    }

    /**
     * Pose RESTRICT sur les trois clés (idempotent : une clé déjà en RESTRICT ou NO ACTION n'est pas touchée).
     *
     * Les types des colonnes liées sont contrôlés AVANT toute instruction DDL :
     * sous MySQL, chaque ALTER TABLE est validé immédiatement ; sans ce
     * contrôle, une incompatibilité sur la troisième clé laissait les deux
     * premières déjà modifiées (échec partiel constaté, erreur MySQL 3780).
     */
    public static function appliquerRestrict(): void
    {
        self::exigerTypesCompatibles();
        self::changerRegle('restrict');
    }

    /**
     * Type comparable d'une colonne : type de base et signe (« bigint unsigned »,
     * « bigint »), sans la largeur d'affichage ; null si la colonne est absente.
     */
    public static function typeColonne(string $table, string $colonne): ?string
    {
        $c = DB::table('information_schema.COLUMNS')
            ->where('TABLE_SCHEMA', DB::connection()->getDatabaseName())
            ->where('TABLE_NAME', $table)->where('COLUMN_NAME', $colonne)
            ->first(['DATA_TYPE', 'COLUMN_TYPE']);
        if ($c === null) {
            return null;
        }

        return strtolower((string) $c->DATA_TYPE).(str_contains(strtolower((string) $c->COLUMN_TYPE), 'unsigned') ? ' unsigned' : '');
    }

    /**
     * Incompatibilité de type entre une colonne et la clé primaire `id` de la
     * table qu'elle référence (une clé étrangère exige le même type et le même
     * signe des deux côtés), ou null si les deux colonnes sont compatibles.
     */
    public static function incompatibiliteDeType(string $table, string $colonne, string $reference): ?string
    {
        $enfant = self::typeColonne($table, $colonne);
        $parent = self::typeColonne($reference, 'id');
        if ($enfant !== null && $enfant === $parent) {
            return null;
        }

        return "{$table}.{$colonne} (".($enfant ?? 'colonne absente').") incompatible avec {$reference}.id (".($parent ?? 'colonne absente').')';
    }

    /** @return list<string> incompatibilités de type des trois clés M-2 (vide si toutes sont compatibles) */
    public static function incompatibilitesDeTypes(): array
    {
        $ecarts = [];
        foreach (self::CLES_RESTRICT as [$table, $colonne, $reference]) {
            $ecart = self::incompatibiliteDeType($table, $colonne, $reference);
            if ($ecart !== null) {
                $ecarts[] = $ecart;
            }
        }

        return $ecarts;
    }

    /**
     * Interrompt (exception), sans AUCUNE modification de structure, si une
     * colonne liée par l'une des trois clés M-2 n'a pas le type et le signe de
     * la clé primaire qu'elle référence. Lecture seule.
     */
    public static function exigerTypesCompatibles(): void
    {
        $ecarts = self::incompatibilitesDeTypes();
        if ($ecarts === []) {
            return;
        }

        throw new RuntimeException('GESTOK H2e : types incompatibles entre colonnes liées, aucune contrainte modifiée : '
            .implode(' | ', $ecarts).'. Une clé étrangère exige le même type et le même signe des deux côtés. '
            .'Pour articles.type_article_id, appliquer d’abord la migration 2026_12_17_000004_aligner_le_type_de_articles_type_article_id ; '
            .'pour toute autre colonne, analyser la structure avant de relancer. Voir docs/PROCEDURE_MISE_A_JOUR_GESTOK.md.');
    }

    /** Rétablit CASCADE sur les trois clés (retour arrière de la migration H2e). */
    public static function retablirCascade(): void
    {
        self::changerRegle('cascade');
    }

    private static function changerRegle(string $regle): void
    {
        foreach (self::CLES_RESTRICT as $nomStandard => [$table, $colonne, $reference]) {
            $actuelle = self::lireCle($table, $colonne, $reference);
            $dejaFaite = $actuelle !== null && ($regle === 'restrict'
                ? in_array($actuelle->DELETE_RULE, self::REGLES_RESTRICT, true)
                : $actuelle->DELETE_RULE === 'CASCADE');
            if ($dejaFaite) {
                continue;
            }
            Schema::table($table, function (Blueprint $t) use ($actuelle, $nomStandard, $colonne, $reference, $regle) {
                if ($actuelle !== null) {
                    $t->dropForeign($actuelle->CONSTRAINT_NAME);
                }
                $cle = $t->foreign($colonne, $nomStandard)->references('id')->on($reference);
                $regle === 'restrict' ? $cle->restrictOnDelete() : $cle->cascadeOnDelete();
            });
        }
    }

    /** Contrainte portée par (table, colonne) vers la table référencée, ou null. */
    private static function lireCle(string $table, string $colonne, string $reference): ?object
    {
        $base = DB::connection()->getDatabaseName();

        return DB::table('information_schema.KEY_COLUMN_USAGE as k')
            ->join('information_schema.REFERENTIAL_CONSTRAINTS as r', function ($j) {
                $j->on('r.CONSTRAINT_SCHEMA', '=', 'k.CONSTRAINT_SCHEMA')->on('r.CONSTRAINT_NAME', '=', 'k.CONSTRAINT_NAME');
            })
            ->where('k.TABLE_SCHEMA', $base)->where('k.TABLE_NAME', $table)->where('k.COLUMN_NAME', $colonne)
            ->where('k.REFERENCED_TABLE_NAME', $reference)
            ->select('k.CONSTRAINT_NAME', 'r.DELETE_RULE')
            ->first();
    }

    /* ------------------------------------------------------------------
     | Moteur et vérification
     * ------------------------------------------------------------------ */

    /**
     * @return array{nom: string, version: string, version_complete: string, compatible: bool, minimale: string,
     *               log_bin: string, log_bin_trust_function_creators: string}
     */
    public static function moteur(): array
    {
        $l = DB::selectOne('SELECT VERSION() AS v, @@log_bin AS log_bin, @@log_bin_trust_function_creators AS confiance');
        $complete = (string) $l->v;
        $mariadb = stripos($complete, 'mariadb') !== false;
        preg_match('/^(\d+\.\d+\.\d+)/', $complete, $m);
        $version = $m[1] ?? '0.0.0';
        $minimale = $mariadb ? self::VERSION_MINIMALE_MARIADB : self::VERSION_MINIMALE_MYSQL;

        return [
            'nom' => $mariadb ? 'MariaDB' : 'MySQL',
            'version' => $version,
            'version_complete' => $complete,
            'compatible' => version_compare($version, $minimale, '>='),
            'minimale' => $minimale,
            'log_bin' => (string) $l->log_bin,
            'log_bin_trust_function_creators' => (string) $l->confiance,
        ];
    }

    /** Interrompt si le pilote n'est pas MySQL/MariaDB ou si la version est insuffisante. */
    public static function exigerMoteurCompatible(): void
    {
        if (DB::getDriverName() !== 'mysql') {
            throw new RuntimeException('GESTOK H2e : les protections en base exigent MySQL ou MariaDB (pilote « mysql ») ; pilote actuel : '.DB::getDriverName().'.');
        }
        $moteur = self::moteur();
        if (! $moteur['compatible']) {
            throw new RuntimeException("GESTOK H2e : {$moteur['nom']} {$moteur['version']} ne permet pas d'installer les protections "
                ."(plusieurs déclencheurs sur le même événement) : version minimale {$moteur['minimale']}.");
        }
    }

    /**
     * Vérification complète, en lecture seule : moteur, déclencheurs
     * (présence, table, moment, événement, corps exact, propriétaire) et clés
     * RESTRICT. Une erreur de lecture est un contrôle non conforme
     * (« impossible à vérifier »), jamais une réussite.
     *
     * @return list<array{controle: string, conforme: bool, detail: string}>
     */
    public static function verifier(): array
    {
        try {
            $moteur = self::moteur();
            $controles = [[
                'controle' => 'Moteur',
                'conforme' => DB::getDriverName() === 'mysql' && $moteur['compatible'],
                'detail' => "{$moteur['nom']} {$moteur['version_complete']} (minimum {$moteur['minimale']}) ; log_bin = {$moteur['log_bin']}, "
                    ."log_bin_trust_function_creators = {$moteur['log_bin_trust_function_creators']}",
            ]];

            return array_merge($controles, self::verifierDeclencheurs(), self::verifierCles());
        } catch (\Throwable $e) {
            return [['controle' => 'Lecture des protections', 'conforme' => false, 'detail' => 'impossible à vérifier : '.$e->getMessage()]];
        }
    }

    /** Vrai seulement si tous les contrôles sont conformes. */
    public static function conformes(?array $controles = null): bool
    {
        $controles ??= self::verifier();

        return $controles !== [] && ! in_array(false, array_column($controles, 'conforme'), true);
    }

    /** Interrompt (exception) si une protection obligatoire est absente, incorrecte ou impossible à vérifier. */
    public static function exigerProtectionsConformes(): void
    {
        $anomalies = array_filter(self::verifier(), fn ($c) => ! $c['conforme']);
        if ($anomalies !== []) {
            throw new RuntimeException('GESTOK H2e : protections en base non conformes : '
                .implode(' | ', array_map(fn ($c) => "{$c['controle']} : {$c['detail']}", $anomalies)));
        }
    }

    /** @return list<array{controle: string, conforme: bool, detail: string}> */
    private static function verifierDeclencheurs(): array
    {
        $lus = self::lireDeclencheurs(array_keys(self::DEFINITIONS));
        $controles = [];
        foreach (self::DEFINITIONS as $nom => [$groupe, $table, $moment, $evenement]) {
            $libelle = "Déclencheur {$nom} ({$groupe})";
            $d = $lus[$nom] ?? null;
            if ($d === null) {
                $controles[] = ['controle' => $libelle, 'conforme' => false, 'detail' => 'ABSENT'];

                continue;
            }
            $ecarts = [];
            if ($d->EVENT_OBJECT_TABLE !== $table) {
                $ecarts[] = "rattaché à {$d->EVENT_OBJECT_TABLE} au lieu de {$table}";
            }
            if (strtoupper($d->ACTION_TIMING) !== $moment || strtoupper($d->EVENT_MANIPULATION) !== $evenement) {
                $ecarts[] = "{$d->ACTION_TIMING} {$d->EVENT_MANIPULATION} au lieu de {$moment} {$evenement}";
            }
            if (strtoupper((string) $d->ACTION_ORIENTATION) !== 'ROW') {
                $ecarts[] = 'pas FOR EACH ROW';
            }
            if (self::normaliser((string) $d->ACTION_STATEMENT) !== self::normaliser(self::CORPS[$nom])) {
                $ecarts[] = 'contenu différent de la protection attendue';
            }
            $proprietaire = (string) $d->DEFINER;
            if ($proprietaire === '') {
                $ecarts[] = 'propriétaire inconnu';
            } elseif (self::proprietaireExiste($proprietaire) === false) {
                $ecarts[] = "propriétaire {$proprietaire} introuvable sur le serveur";
            }
            $controles[] = [
                'controle' => $libelle,
                'conforme' => $ecarts === [],
                'detail' => $ecarts === []
                    ? "présent, {$moment} {$evenement} sur {$table}, contenu conforme, propriétaire {$proprietaire}"
                    : 'présent mais NON CONFORME : '.implode(' ; ', $ecarts),
            ];
        }

        return $controles;
    }

    /** @return list<array{controle: string, conforme: bool, detail: string}> */
    private static function verifierCles(): array
    {
        $controles = [];
        foreach (self::CLES_RESTRICT as [$table, $colonne, $reference]) {
            $libelle = "Clé étrangère {$table}.{$colonne} → {$reference}";
            $cle = self::lireCle($table, $colonne, $reference);
            $incompatibilite = self::incompatibiliteDeType($table, $colonne, $reference);
            $types = $incompatibilite === null ? '' : " ; types incompatibles : {$incompatibilite}";
            $controles[] = $cle === null
                ? ['controle' => $libelle, 'conforme' => false, 'detail' => 'ABSENTE'.$types]
                : [
                    'controle' => $libelle,
                    'conforme' => in_array($cle->DELETE_RULE, self::REGLES_RESTRICT, true) && $incompatibilite === null,
                    'detail' => "{$cle->CONSTRAINT_NAME}, ON DELETE {$cle->DELETE_RULE}"
                        .(in_array($cle->DELETE_RULE, self::REGLES_RESTRICT, true) ? ($types === '' ? ' (conforme)' : '') : ' : RESTRICT attendu')
                        .$types,
                ];
        }

        return $controles;
    }

    /** @return array<string, object> déclencheurs présents (nom => ligne de information_schema.TRIGGERS) */
    private static function lireDeclencheurs(array $noms): array
    {
        return DB::table('information_schema.TRIGGERS')
            ->where('TRIGGER_SCHEMA', DB::connection()->getDatabaseName())
            ->whereIn('TRIGGER_NAME', $noms)
            ->get(['TRIGGER_NAME', 'EVENT_OBJECT_TABLE', 'EVENT_MANIPULATION', 'ACTION_TIMING', 'ACTION_ORIENTATION', 'ACTION_STATEMENT', 'DEFINER'])
            ->keyBy('TRIGGER_NAME')->all();
    }

    /**
     * Le compte propriétaire existe-t-il ? null si la table des comptes n'est
     * pas lisible par le compte courant (information non disponible).
     */
    private static function proprietaireExiste(string $definer): ?bool
    {
        [$utilisateur, $hote] = array_pad(explode('@', $definer, 2), 2, '');
        try {
            return DB::table('mysql.user')->where('User', $utilisateur)->where('Host', $hote)->exists();
        } catch (\Throwable) {
            return null;
        }
    }

    private static function groupeDuControle(array $controle): ?string
    {
        foreach (self::DEFINITIONS as $nom => [$groupe]) {
            if (str_starts_with($controle['controle'], "Déclencheur {$nom} ")) {
                return $groupe;
            }
        }

        return null;
    }

    /**
     * Forme comparable d'un corps de déclencheur : espaces regroupés, casse
     * ignorée, et apostrophe échappée ('' ) ramenée à une seule : MySQL 8
     * restitue `l'origine` dans information_schema là où MariaDB conserve
     * `l''origine` (constaté sur MySQL 8.0.33 et MariaDB 10.11.14).
     */
    private static function normaliser(string $sql): string
    {
        return strtolower(trim((string) preg_replace('/\s+/', ' ', str_replace("''", "'", $sql))));
    }

    private static function compteNormalise(string $compte): string
    {
        return str_replace(['`', "'"], '', $compte);
    }
}

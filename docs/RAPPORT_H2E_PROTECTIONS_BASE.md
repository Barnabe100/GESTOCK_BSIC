# Rapport H2e : protections en base de l'intégrité du stock

| | |
|---|---|
| **Date** | 18-12-2026 |
| **Branche** | `feature/etats-stock-cmup`, HEAD de départ `f492cc6` (H2d), inchangé |
| **Périmètre validé** | M-1 option A (mouvements immuables), M-2 (RESTRICT sur trois clés), M-3 abandonné |
| **Références** | `docs/RAPPORT_H2E0_PREREQUIS_PRODUCTION.md`, `docs/RAPPORT_H2_DIAGNOSTIC_REGISTRE_STOCK.md` (§§ 7 et 9), `docs/RAPPORT_H2D_PROTECTION_MODELES_STOCK.md` |
| **Bases utilisées** | `gestok_test` (MariaDB 10.11.14) ; instance MySQL 8.0.33 **jetable** (port 3308). **Aucune connexion à une base de production** |
| **Git** | Aucun commit, push, merge ni rebase |

---

## 1. Résumé

| Exigence | Réalisation |
|---|---|
| M-1 : aucun mouvement modifiable ni supprimable | Deux déclencheurs sur `mouvement_stocks`, `BEFORE UPDATE` et `BEFORE DELETE`, inconditionnels (`SIGNAL SQLSTATE '45000'`) |
| M-2 : pas de cascade vers le journal | `mouvement_stocks.article_id`, `articles.categorie_id`, `articles.type_article_id` : `CASCADE` → `RESTRICT` |
| Ordre des migrations | Migration distincte `2026_12_18_000001`, postérieure à `2026_12_17_000002` (colonnes `sens`, `inventaire_ligne_id`) ; déclencheurs rangés par groupes |
| Protections jamais silencieusement absentes | La migration H2e n'intercepte aucune erreur pour continuer : moteur trop ancien, orphelins, privilège manquant ou protection non conforme → exception explicite, migration non enregistrée |
| Vérification réelle | `gestok:verifier-protections-base` contrôle 8 points : moteur, 4 déclencheurs (présence, table, moment, événement, contenu exact, propriétaire) et 3 clés. Le même contrôle est intégré, non facultatif, à `gestok:verifier-prerequis` |
| Orphelins | Contrôlés avant toute modification ; jamais corrigés automatiquement ; diagnostic avec identifiants et requêtes |
| Documentation | Procédure de mise à jour (§ 4 bis, 10 étapes), installation neuve, ce rapport |

## 2. Fichiers créés et modifiés

**Créés :**

| Fichier | Rôle |
|---|---|
| `database/migrations/2026_12_18_000001_proteger_les_mouvements_de_stock_en_base.php` | Migration H2e (M-1, M-2), stricte et rejouable |
| `tests/Feature/Stock/H2eProtectionsBaseTest.php` | 9 tests : protections SQL, opérations métier, vérification |
| `tests/Feature/Stock/H2eMigrationsProtectionsTest.php` | 6 tests : installation neuve, retour arrière, nouvelle exécution, orphelins, détection d'altération |
| `docs/RAPPORT_H2E_PROTECTIONS_BASE.md` | Ce rapport |

**Modifiés :**

| Fichier | Modification |
|---|---|
| `app/Support/ProtectionsBase.php` | Groupes de déclencheurs (`anomalie_d`, `h2e`), définitions et corps exacts, installation stricte, orphelins, RESTRICT et CASCADE idempotents, moteur et version, vérification complète |
| `app/Console/Commands/VerifierProtectionsBase.php` | Vérification complète (et non plus la seule présence des noms), code 0 seulement si tout est conforme |
| `app/Console/Commands/VerifierPrerequis.php` | Intègre la vérification des protections (non facultative) |
| `tests/Feature/Evolution/AnomaliesFinalesTest.php` | L'ancienne tolérance (« autres colonnes modifiables, origine absente renseignable ») devient un refus vérifié, données relues inchangées (option A) |
| `tests/Feature/Stock/DiagnosticCoherenceStockTest.php` | `test_base_sans_article` : base vide obtenue sans insérer le jeu connu, au lieu de supprimer les mouvements (désormais interdit) ; même assertion, plus un contrôle de base vide |
| `tests/Feature/Lot0/SchemaBaseDeTestTest.php` | Règle attendue de `articles_type_article_id_foreign` : `RESTRICT` (M-2) ; nom inchangé |
| `docs/PROCEDURE_MISE_A_JOUR_GESTOK.md` | Avertissement initial, § 4 bis (10 étapes), § 7 (vérification obligatoire) |
| `docs/INSTALLATION_SECRETS.md` | Installation neuve : privilèges et vérification des protections |

Le rapport d'audit `docs/RAPPORT_H2E0_PREREQUIS_PRODUCTION.md` (mission précédente) reste non suivi et n'a pas été modifié.

**Non modifiés :**
- règles métier ;
- circuits de validation ;
- quantités accordées ;
- valorisation CMUP ;
- `RegistreStock` ;
- gardes H2d ;
- modèles ;
- contrôleurs ;
- `.env` et configuration.

## 3. Déclencheurs

| Nom | Groupe | Table | Moment et événement | Effet | Message |
|---|---|---|---|---|---|
| `demandes_interdire_suppression_si_mouvements` | `anomalie_d` (historique) | `demandes` | BEFORE DELETE | Refuse la suppression d'une demande à l'origine de mouvements | `GESTOK : demande a l'origine de mouvements de stock, suppression interdite.` |
| `mouvements_origine_immuable` | `anomalie_d` (historique) | `mouvement_stocks` | BEFORE UPDATE | Refuse la modification d'une origine renseignée | `GESTOK : l'origine d'un mouvement de stock est immuable.` |
| **`mouvements_modification_interdite`** | **`h2e`** | `mouvement_stocks` | BEFORE UPDATE | **Refuse toute modification, quelle que soit la colonne** | `GESTOK : un mouvement de stock est immuable, modification interdite.` |
| **`mouvements_suppression_interdite`** | **`h2e`** | `mouvement_stocks` | BEFORE DELETE | **Refuse toute suppression** | `GESTOK : un mouvement de stock est immuable, suppression interdite.` |

**Comportements vérifiés par les tests :**
- **`REPLACE INTO` :** il supprime puis réinsère, et il est donc refusé.
- **`INSERT … ON DUPLICATE KEY UPDATE` :** il modifie la ligne existante, et il est donc refusé.
- **Insertion :** elle reste possible, que ce soit par `RegistreStock` ou par l'outil de test `EtatStockHistorique`.
- **Deux `BEFORE UPDATE` :** ils coexistent (MySQL ≥ 5.7.2, MariaDB ≥ 10.2.3).

## 4. Clés étrangères (M-2)

Les noms réels ont été lus avant modification dans `gestok_test` et dans la base MySQL 8. Ils sont conservés.

| Contrainte | Créée par | Avant | Après |
|---|---|---|---|
| `mouvement_stocks_article_id_foreign` | `2026_05_27_004247` | CASCADE | **RESTRICT** |
| `articles_categorie_id_foreign` | `2026_04_14_173341` | CASCADE | **RESTRICT** |
| `articles_type_article_id_foreign` | `2026_07_28_235701` | CASCADE | **RESTRICT** |

**Fonctionnement :**
- La contrainte est retrouvée par (table, colonne, table référencée), et non par son nom.
- Une contrainte déjà en `RESTRICT` ou `NO ACTION` n'est pas touchée.
- Le retour arrière remet `CASCADE` sous le même nom.

**Effets :**
- Un article qui a des mouvements ne peut plus être supprimé, même par SQL (erreur 1451). Cela s'ajoute au refus Eloquent de H2d (D-2).
- Une catégorie ou un type encore référencé ne peut plus être supprimé : la chaîne catégorie → articles → mouvements ne peut plus effacer le journal.
- **Aucun impact applicatif :** catégories, types et articles sont archivés, jamais supprimés.

**Hors périmètre, conservés et documentés :**
- `article_commande.article_id` et `article_demande.article_id` : CASCADE ;
- `mouvement_stocks.user_id` : SET NULL (couvert par la règle Q9 : un compte porteur de mouvements n'est jamais supprimé).

## 5. Architecture des groupes et des migrations

```
2026_11_30_000002 (historique, inchangée)
   └─ ProtectionsBase::creer()  → groupe « anomalie_d » seulement
      (tolère un échec : avertissement ; comportement historique conservé)
2026_12_17_000002 (colonnes sens, inventaire_ligne_id)
2026_12_18_000001 (H2e, stricte)
   up()   : moteur compatible ? → orphelins ? → RESTRICT ×3 →
            groupe « anomalie_d » recréé s'il est absent ou non conforme →
            groupe « h2e » créé → propriétaire = compte de migration ? →
            vérification complète ; toute anomalie → exception
   down() : supprime le SEUL groupe « h2e » ; CASCADE ×3 ; historiques conservés
```

**Base neuve :** les déclencheurs H2e sont créés après toutes les colonnes. Si l'ancienne migration n'a pas pu créer le groupe historique (privilèges), la migration H2e le recrée. Elle échoue si c'est impossible.

**Base déjà initialisée :** seule la migration H2e s'exécute.

**Rejouabilité :**
- les déclencheurs sont recréés par `DROP IF EXISTS` puis `CREATE` ;
- les clés déjà en RESTRICT ne sont pas touchées.

**DDL non transactionnel (limite).** Une instruction DDL n'est pas annulable sous MySQL et MariaDB : si l'installation des déclencheurs échoue, les clés déjà passées en RESTRICT le restent. La migration n'est pas enregistrée, et sa nouvelle exécution, une fois la condition corrigée, complète l'installation. C'est ce qu'a constaté l'épreuve MySQL 8 (§ 10).

## 6. Vérification des protections

`ProtectionsBase::verifier()`, en lecture seule sur `information_schema`, produit 8 contrôles :

| Contrôle | Conforme si |
|---|---|
| Moteur | Pilote `mysql`, version ≥ 5.7.2 (MySQL) ou ≥ 10.2.3 (MariaDB). Le détail affiche la version complète, `log_bin` et `log_bin_trust_function_creators` |
| 4 déclencheurs | Présent ; table, moment et événement attendus ; `FOR EACH ROW` ; **corps identique** au corps attendu (espaces et casse normalisés, apostrophe échappée ramenée à une seule, voir ci-dessous) ; propriétaire renseigné, et existant si la table des comptes est lisible |
| 3 clés | Présente ; `DELETE_RULE` = `RESTRICT` ou `NO ACTION` |

**Sorties :**
- `[OK]` ou `[ANOMALIE]` pour chaque contrôle ;
- code 0 uniquement si tout est conforme ;
- une erreur de lecture donne un contrôle « impossible à vérifier », donc un échec.

**Utilisations :**
- `gestok:verifier-protections-base` ;
- `gestok:verifier-prerequis`, où le contrôle n'est pas facultatif ;
- la fin de la migration H2e ;
- le tableau de bord SuperAdmin, qui continue de lire la présence par `etat()`, avec désormais 4 déclencheurs.

**Écart réel entre les moteurs, découvert et traité.** MySQL 8.0.33 restitue dans `information_schema.TRIGGERS.ACTION_STATEMENT` la chaîne `l'origine`, là où MariaDB 10.11.14 conserve `l''origine`. Sans traitement, les déclencheurs historiques étaient déclarés non conformes sous MySQL. La normalisation ramène `''` à `'` des deux côtés de la comparaison. Le contrôle du reste du contenu est inchangé, et un déclencheur au contenu altéré reste détecté (test dédié, sur les deux moteurs).

## 7. Résultats MariaDB 10.11.14 (`gestok_test`)

| Campagne | Résultat |
|---|---|
| Tests H2e (`H2eProtectionsBaseTest` : 9, `H2eMigrationsProtectionsTest` : 6) | **15 réussis** |
| Suite complète (`php artisan test`), 1re campagne | 1 219 tests : 1 216 réussis, 3 échecs : les 2 échecs Breeze, plus `SchemaBaseDeTestTest::test_la_contrainte_type_article_est_identique_a_l_origine`, qui exigeait encore CASCADE. Ce test a été adapté (règle M-2 validée, nom conservé) |
| **Suite complète, campagne finale** | **1 219 tests : 1 217 réussis, 2 échecs** |
| Référence H2d (D-4 et D-5) | 1 204 tests : 1 202 réussis, 2 échecs |
| Différence | +15 tests (H2e), +15 réussis, **0 nouvel échec** |

Échecs : `AuthenticationTest::test_users_can_logout` et `ExampleTest` (`GET /` renvoie 404), les 2 échecs Breeze historiques.

## 8. Résultats MySQL 8.0.33 (instance jetable, base `gestok_h2a_test`)

| Campagne | Résultat |
|---|---|
| Tests H2e (15) | **15 réussis** (94 + 64 assertions) ; également 15 réussis sur une base nommée `gestok_test` |
| Tests adaptés (`AnomaliesFinalesTest`, `DiagnosticCoherenceStockTest`, `SchemaBaseDeTestTest`) | Réussis, sauf `test_les_tests_ciblent_la_base_isolee` (garde-fou du nom de base, historique) |
| **Suite complète (`phpunit -c phpunit-mysql8.xml tests`)** | **1 219 tests : 1 212 réussis, 7 échecs, 1 avertissement PHPUnit** |
| Référence H2d | 1 204 tests : 1 197 réussis, 7 échecs, 1 avertissement |
| Différence | +15 tests, +15 réussis ; **liste des échecs identique** à la référence (comparaison par script) |
| Rejeu des 5 échecs liés au nom de base (`phpunit-mysql8-gestok_test.xml`) | **5 réussis**, dont `test_d2_17_migration_des_mouvements_existants_sans_invention` |
| Épreuve des privilèges (compte sans SUPER, journalisation binaire) | Voir les §§ 9 et 10 |

Les 7 échecs se répartissent ainsi :
- les 2 échecs Breeze historiques ;
- 5 garde-fous qui exigent une base nommée `gestok_test` : `CorrectifsFinauxTransactionsTest` × 3, `Lot3NumerotationConcurrenceTest::test_34_…`, `SchemaBaseDeTestTest::test_les_tests_ciblent_la_base_isolee`. Ils réussissent sur une telle base.

L'avertissement PHPUnit existait déjà : `Tests\Support\GardeBaseDeTest` n'étend pas `TestCase`.

## 9. Installation neuve

| Moteur | Résultat |
|---|---|
| MariaDB 10.11 | `migrate:fresh` (chaque test `DatabaseMigrations`, et `test_installation_complete_sur_une_base_neuve`) : 4 déclencheurs, 3 RESTRICT, vérification conforme, propriétaire = compte de migration |
| MySQL 8.0 (compte `root`) | Idem (mêmes tests) |
| MySQL 8.0, compte de migration **sans SUPER**, `log_bin = 1`, `log_bin_trust_function_creators = 0` | **`migrate` échoue (code 1)** avec un message explicite (erreur 1419) ; migration H2e non enregistrée ; vérification : 4 déclencheurs ABSENTS, code 1 |
| Même compte, après `log_bin_trust_function_creators = 1` positionné par l'administrateur de l'instance jetable | `migrate` réussit (code 0) ; la migration H2e **recrée aussi les 2 déclencheurs historiques** que l'ancienne migration n'avait pas pu créer ; après remise de la variable à 0, vérification et prérequis renvoient 0 ; propriétaire `h2e_migration@127.0.0.1` |

## 10. Migration et retour arrière

| Scénario | Résultat |
|---|---|
| Retour arrière de la seule migration H2e (tests : migration H2e vérifiée enregistrée et dernière avant le retour arrière) | Déclencheurs H2e supprimés, **historiques conservés**, trois clés en CASCADE ; vérification : code 1, anomalies listées ; prérequis : échec |
| Nouvelle exécution sur une base initialisée **avec données** | Réussie ; données relues identiques ; vérification conforme |
| Second cycle retour arrière puis migration | Identique (rejouable) |
| Groupe historique supprimé avant la migration H2e | Recréé par la migration H2e |
| Références orphelines (mouvement sans article, article sans catégorie) | Migration interrompue : message avec nombres et identifiants ; **aucune** clé modifiée, aucun déclencheur H2e, aucune donnée corrigée, migration non enregistrée. Après traitement des données, la migration aboutit |
| Déclencheur remplacé par un corps qui ne protège rien | Vérification : « contenu différent de la protection attendue », code 1 ; `exigerProtectionsConformes()` lève une exception |
| Déclencheur supprimé, clé remise en CASCADE | Détectés ; `appliquerRestrict()` ne corrige que la clé concernée |
| MySQL 8 sans SUPER : retour arrière puis nouvelle exécution, variable à 0 | Retour arrière réussi ; nouvelle exécution : **échec explicite** sur le groupe « h2e » |

**Procédure de retour arrière en exploitation** (identique à `docs/PROCEDURE_MISE_A_JOUR_GESTOK.md`, § 4 bis, étape 10), dans cet ordre :
1. exécuter `php artisan migrate:status` ;
2. vérifier que la migration `2026_12_18_000001_proteger_les_mouvements_de_stock_en_base` est bien indiquée comme **Ran** ;
3. uniquement si elle est bien enregistrée, exécuter :

   ```bash
   php artisan migrate:rollback --path=database/migrations/2026_12_18_000001_proteger_les_mouvements_de_stock_en_base.php
   ```

   L'option `--path` limite le retour arrière à ce seul fichier : toute autre migration est ignorée.

> **Avertissement :** ne **jamais** exécuter cette procédure de retour arrière si la migration H2e a échoué ou n'a pas été enregistrée dans la table des migrations (`migrate:status` ne l'indique pas comme **Ran**). Dans ce cas, ne lancer **aucun** retour arrière, ni général ni ciblé : un retour arrière général annulerait la dernière migration enregistrée, par exemple `2026_12_17_000003`, qui supprime les rôles ControleurStock et ValidateurInventaire et leurs permissions. Diagnostiquer l'état de la base (`php artisan gestok:verifier-protections-base`, messages de la migration), puis corriger la condition manquante et relancer `php artisan migrate --force`.

## 11. Échecs persistants et nouveaux échecs

- **Persistants, historiques, non attribuables à H2e :**
  - MariaDB : les 2 échecs Breeze ;
  - MySQL 8 : les 2 échecs Breeze, plus les 5 garde-fous liés au nom de la base, qui réussissent sur `gestok_test`.
- **Nouvel échec introduit par H2e : aucun dans la campagne finale.** Le seul écart apparu en 1re campagne (`SchemaBaseDeTestTest`, règle CASCADE attendue) a été corrigé conformément à M-2.
- **La suite n'est pas entièrement verte :** les échecs historiques ci-dessus demeurent.

## 12. Limites techniques restantes

1. **`TRUNCATE` et cascades.** `TRUNCATE mouvement_stocks` et les actions de clé étrangère (SET NULL de `user_id`) n'exécutent pas les déclencheurs. Le privilège `DROP` doit donc être retiré du compte applicatif si l'exploitation le permet.
2. **Cascades hors périmètre :** `article_commande` et `article_demande` vers `articles` (CASCADE), `mouvement_stocks.user_id` (SET NULL).
3. **Compte propriétaire.** Les déclencheurs s'exécutent avec les droits de leur propriétaire. S'il est supprimé, les écritures sur `demandes` (suppression) et `mouvement_stocks` (modification et suppression, déjà interdites) échouent. Son existence n'est vérifiée que si `mysql.user` est lisible par le compte courant ; sinon, elle n'est pas affirmée.
4. **DDL non transactionnel** (§ 5) : un état partiel est possible en cas d'échec, puis complété par une nouvelle exécution.
5. **Privilèges sous MariaDB avec journalisation binaire : non éprouvés.** MariaDB 10.11 de test a `log_bin = 0`, et je n'ai pas modifié sa configuration. Seul MySQL 8.0.33 a été éprouvé avec la journalisation binaire.
6. **Versions intermédiaires :** seules MariaDB 10.11.14 et MySQL 8.0.33 sont testées. Les minimums 5.7.2 et 10.2.3 relèvent de la documentation des éditeurs.
7. **Réflexion PHP et accès SQL d'administration :** un compte disposant de `TRIGGER` peut supprimer les déclencheurs. La vérification le détecte, mais ne l'empêche pas.

## 13. Conditions encore nécessaires pour la production

D'après le rapport H2e-0, elles restent à établir :
- le moteur, la version et l'hébergement ;
- un compte technique durable disposant de `TRIGGER`, et, si la journalisation binaire est active, de `SUPER` ou de l'accord de l'administrateur pour `log_bin_trust_function_creators = 1` le temps de la migration ;
- une sauvegarde et une restauration éprouvées (clause `DEFINER`) ;
- l'exécution de la procédure, § 4 bis, étapes 1 à 10.

**Rien n'a été validé sur un environnement de production.**

## 14. Garanties

- **Bases :**
  - aucune connexion à une base de production ;
  - MariaDB : base `gestok_test` ;
  - MySQL 8 : instance jetable (bases de test, plus une base et un compte d'épreuve créés puis supprimés ; variable globale modifiée le temps de l'épreuve, puis remise à 0).
- **Aucune modification** de `.env`, de configuration, de secret, de règle métier, de circuit, de CMUP ni de `RegistreStock`.
- **Git :** aucun commit, push, merge ni rebase.

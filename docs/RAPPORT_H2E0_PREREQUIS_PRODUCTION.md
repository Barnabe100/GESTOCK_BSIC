# Rapport H2e-0 : prérequis de production des protections en base

| | |
|---|---|
| **Date** | 18-12-2026 |
| **Branche** | `feature/etats-stock-cmup`, HEAD `f492cc6` (H2d) |
| **Nature** | Audit en lecture seule. Seul ce rapport est ajouté. Aucun code, aucune migration, aucune base, aucun déclencheur ni aucune configuration n'a été modifié. Aucune connexion à une base de production. |
| **Références** | `docs/REEVALUATION_STOCK_INVENTAIRE_FEUILLE_DE_ROUTE.md` (version 2), `docs/RAPPORT_H2_DIAGNOSTIC_REGISTRE_STOCK.md` (§§ 7, 9, 10), `docs/RAPPORT_H2D_PROTECTION_MODELES_STOCK.md`, cadrage H2e (réponse du 18-12-2026 dans la conversation) |

**Statut de chaque élément :**
- **[F]** fait vérifié dans le dépôt, ou par lecture seule de la base de test locale ;
- **[H]** hypothèse, ou élément de documentation des éditeurs à confirmer sur la version cible ;
- **[R]** recommandation.

## Synthèse

1. **Le moteur et la version de production ne sont identifiés nulle part dans le dépôt [F].** Rien ne les fixe : ni fichier Docker ou Compose, ni intégration continue, ni script de déploiement, ni document d'exploitation. Le seul indice est la validation H2a, faite sur MySQL 8 « pour la première mise en production » (rapport H2a MySQL 8). Ce n'est pas une spécification.
2. **Sur MySQL 8 avec la journalisation binaire active (valeur par défaut), les déclencheurs ne se créent pas** quand le compte de déploiement n'a pas `SUPER` et que `log_bin_trust_function_creators = 0`. C'est un fait constaté sur MySQL 8.0.33 [F]. La migration actuelle tolère cet échec : elle le journalise et la protection est simplement absente.
3. **M-1 et M-2 sont compatibles avec MariaDB 10.11 et MySQL 8.0** [F/H]. Les conditions d'un déploiement fiable sont :
   - un compte propriétaire durable pour les déclencheurs ;
   - le privilège requis par la journalisation binaire ;
   - une vérification obligatoire après la migration.
4. **GESTOK n'est pas prêt pour une mise en production complète.** H2e-0 est la partie la plus avancée, mais restent à faire :
   - la chronologie des dates (H3, anomalie critique C-03) ;
   - la clôture des commandes (lot I) ;
   - l'archivage des services et départements (lot J) ;
   - les procédures de sauvegarde et de restauration éprouvées ;
   - les informations de production.

   L'audit fonctionnel global recommandait de ne pas mettre en production avant les lots H et I.

---

## A. Environnement de production : éléments identifiés et informations manquantes

### A.1 Ce que contient le dépôt [F]

| Élément | Constat |
|---|---|
| Docker, Compose, CI/CD, scripts de déploiement, `Procfile`, Envoy | **Absents** (aucun fichier `Dockerfile*`, `*compose*.yml`, `.github/`, `*.sh`) |
| `README.md` | Modèle Laravel par défaut, plus un renvoi vers `docs/INSTALLATION_SECRETS.md` |
| `config/database.php` | Connexion par défaut `mysql`, pilote `mysql`, `strict => true`, pas de connexion persistante (`PDO::ATTR_PERSISTENT` absent) |
| `.env.example` (modèle) | `DB_CONNECTION=mysql`, `127.0.0.1:3306`, `APP_ENV=local`, `APP_DEBUG=true`, `QUEUE_CONNECTION=sync`, `SESSION_DRIVER=file`, `CACHE_DRIVER=file` |
| `.env` local (non suivi par Git) | Mêmes réglages non secrets (`local`, `debug` actif, `mysql`, `sync`, `file`). C'est la configuration de **développement**, pas une configuration de production. Aucun secret n'est reproduit ici |
| `phpunit.xml` | Base `gestok_test`, connexion `mysql` |
| `composer.json` | PHP `^8.1`, Laravel `^10.10` (installé : 10.50.5), `spatie/laravel-permission`, `dompdf`, `maatwebsite/excel` |
| Laravel 10 et MariaDB | Pas de pilote `mariadb` distinct (il apparaît en Laravel 11) : MariaDB passe par le pilote `mysql`. La migration des protections accepte `mysql` et `mariadb` |
| Documentation d'exploitation | `docs/PROCEDURE_MISE_A_JOUR_GESTOK.md` (après chaque mise à jour) et `docs/INSTALLATION_SECRETS.md` (installation neuve, secrets). **Aucune ne nomme le moteur ou la version de production** |

### A.2 Moteurs effectivement utilisés pour les tests [F]

| Environnement | Moteur et version | Journalisation binaire | Source |
|---|---|---|---|
| Base de test `gestok_test` | MariaDB 10.11.14 (Ubuntu 24.04) | `log_bin = 0`, `log_bin_trust_function_creators = 0` (lecture du 18-12-2026) | Lecture seule de `information_schema` et des variables |
| Instance jetable (H2a, H2c, H2d) | MySQL 8.0.33 (conda-forge) | `log_bin = 1`, `log_bin_trust_function_creators = 0` | `RAPPORT_H2A_VALIDATION_MYSQL8.md`, § « Observation pour la première mise en production » |
| Instance jetable antérieure | MySQL 8.0.46 | — | `RAPPORT_ANOMALIES_ET_TABLEAUX_DE_BORD.md`, `RAPPORT_CORRECTIFS_FINAUX.md` |

**Déclencheurs dans la base de test** [F] : `mouvements_origine_immuable` et `demandes_interdire_suppression_si_mouvements`, tous deux de propriétaire `root@localhost`.

### A.3 Informations manquantes

| Information | État |
|---|---|
| Moteur de production (MySQL ou MariaDB) | **Introuvable** |
| Version exacte | **Introuvable**. Déjà listée comme point ouvert dans `AUDIT_SCRIPT_DIAGNOSTIC_COMPTES.md` (§ 7, point 2), avec une éventuelle MySQL 5.7 ou MariaDB 10.2 |
| Journalisation binaire et réplication en production | Inconnues |
| Compte utilisé pour `php artisan migrate`, et ses privilèges | Inconnus |
| Hébergement (serveur dédié, mutualisé, service géré) | Inconnu. Un service géré limite souvent `SUPER` et le réglage des variables globales [H] |
| Sauvegardes de production (outil, fréquence, rétention, restauration testée) | Non documentées au-delà d'un exemple `mysqldump` |
| Présence d'une préproduction | Non documentée |

**Ambiguïté documentaire.** Le 16-12-2026, vous avez indiqué que GESTOK n'est pas encore déployé en production et que la première mise en production se ferait sur une base neuve. Or `AUDIT_SCRIPT_DIAGNOSTIC_COMPTES.md` (§ 7, point 1) demande si « le code déployé en production est bien celui de `main` ». Il s'agit probablement d'une installation antérieure, sans rapport avec la future base neuve. **À confirmer.**

---

## B. Comparaison MariaDB et MySQL pour H2e

| Point | MariaDB (10.11 testée) | MySQL (8.0 testé) | Effet pour H2e |
|---|---|---|---|
| Syntaxe `CREATE TRIGGER … BEGIN … END`, `SIGNAL SQLSTATE '45000'`, `<=>` | Identique [F : `ProtectionsBase` fonctionne sur les deux] | Identique [F] | Code commun possible |
| Plusieurs déclencheurs sur le même moment et le même événement | Depuis 10.2.3 [H, doc. éditeur] | Depuis 5.7.2 [H, doc. éditeur] | Un nouveau `BEFORE UPDATE` peut coexister avec `mouvements_origine_immuable` ; **impossible sous MySQL 5.6 ou MariaDB < 10.2.3** |
| `CREATE OR REPLACE TRIGGER` | Oui | Non | Garder `DROP TRIGGER IF EXISTS` puis `CREATE` (schéma actuel) [F] |
| Journalisation binaire par défaut | Désactivée (constaté en test) [F] | **Activée** depuis MySQL 8.0 [F en 8.0.33] | Exigences de privilège différentes en pratique |
| Création sous journalisation binaire sans privilège d'administration | Soumise à `log_bin_trust_function_creators` ; privilège exact à vérifier (MariaDB 10.5.2 a scindé `SUPER` en privilèges plus fins) [H] | Échec sans `SUPER` si la variable vaut 0 [F, rapport H2a] | Prérequis de déploiement (§ C) |
| Déclencheurs et suppressions en cascade (clés étrangères) | Non exécutés [F, documenté dans `ProtectionsBase`] | Non exécutés [F] | Justifie M-2 en complément de M-1 |
| `TRUNCATE` | N'exécute pas les déclencheurs `DELETE` [H, doc. éditeur] | Idem [H] | Limite résiduelle (privilège `DROP`) |
| `information_schema.TRIGGERS` et `REFERENTIAL_CONSTRAINTS` | Disponibles (lus le 18-12) [F] | Disponibles [F, rapport H2a] | Vérification commune possible |
| Pilote Laravel 10 | `mysql` | `mysql` | Distinguer les moteurs par `SELECT VERSION()` si nécessaire |
| `ON DELETE RESTRICT` | Identique à `NO ACTION` en InnoDB [H, doc. éditeur] | Idem [H] | M-2 identique sur les deux moteurs |

---

## C. Privilèges et journalisation binaire

### C.1 Privilèges nécessaires

| Opération | Privilèges | Source |
|---|---|---|
| Migrations ordinaires (tables, index) | `CREATE`, `ALTER`, `DROP`, `INDEX`, `REFERENCES`, `INSERT`, `UPDATE`, `DELETE`, `SELECT` sur la base | [H] usage standard de Laravel |
| M-2 : modifier les clés étrangères | `ALTER` et `REFERENCES` sur les tables concernées | [H] doc. éditeur |
| M-1 : créer ou supprimer un déclencheur | `TRIGGER` sur la table | [F] constaté (la création échoue sinon) et doc. éditeur |
| M-1 sous journalisation binaire, `log_bin_trust_function_creators = 0` | En plus : `SUPER` sous MySQL 8 [F, rapport H2a] ; sous MariaDB ≥ 10.5.2, privilège exact à confirmer sur la version cible [H] | — |
| Alternative | `log_bin_trust_function_creators = 1` le temps de la migration : variable **globale**, à positionner par l'administrateur, puis à rétablir | [F] procédure proposée dans le rapport H2a ; [H] l'évolution de cette variable dans les versions récentes de MySQL est à vérifier sur la version cible |
| Déclencheur créé pour un autre compte (clause `DEFINER`) | `SET_USER_ID` (MySQL 8.0) ou équivalent, ou `SUPER` | [H] doc. éditeur |
| Exécution du compte applicatif | Aucun privilège `TRIGGER` nécessaire pour subir le déclencheur. Les déclencheurs s'exécutent avec les droits de leur **propriétaire** | [H] doc. éditeur |
| Vérification (`gestok:verifier-protections-base`) | Lecture de `information_schema` (sur les objets visibles du compte) | [F] code |

### C.2 Compte propriétaire des déclencheurs [H, doc. éditeur ; R]

**Règles techniques :**
- Le propriétaire est le compte qui crée le déclencheur (`CURRENT_USER`), sauf clause `DEFINER` explicite.
- Si ce compte est supprimé ou perd ses droits, toute modification ou suppression sur la table protégée échoue, avec une erreur du type « le compte propriétaire n'existe pas ». Pour M-1 la conséquence est mineure, car ces écritures sont de toute façon interdites. **Elle est grave pour tout déclencheur posé sur une table modifiée normalement**, ce qui est un argument de plus contre M-3.
- `mysqldump --triggers`, l'exemple de la procédure de mise à jour, écrit la clause `DEFINER`. Une restauration sur un autre serveur, ou avec un autre compte, peut échouer si ce compte n'y existe pas.

**[R]** Créer les déclencheurs avec un **compte technique de déploiement durable**, jamais un compte personnel, et le documenter. Contrôler la colonne `DEFINER` après la migration.

### C.3 Différences de comportement en cas de privilège insuffisant [F]

- La migration `2026_11_30_000002` intercepte `QueryException`. Elle écrit un avertissement dans `storage/logs` et sur la sortie d'erreur, **sans arrêter** `migrate`.
- `gestok:verifier-protections-base` renvoie alors le code 1 (« ABSENT »), et le tableau de bord SuperAdmin affiche une alerte.
- **`gestok:verifier-protections-base` ne figure pas dans `PROCEDURE_MISE_A_JOUR_GESTOK.md`.** `gestok:verifier-prerequis` ne contrôle que l'extension `intl` et les migrations en attente. Une absence peut donc passer inaperçue si personne ne lance la commande.

---

## D. Compatibilité avec M-1 et M-2

### D.1 M-1 : déclencheurs sur `mouvement_stocks`

| Point | Constat |
|---|---|
| Écritures applicatives sur les mouvements | Insertions seulement : `RegistreStock::ecrireMouvement`, et l'outil de test `EtatStockHistorique::mouvement` [F]. Aucune modification ni suppression applicative depuis H2d [F] |
| Données des migrations | `2026_11_29_000006` modifie des mouvements (reprise de l'origine), **avant** les déclencheurs dans l'ordre des migrations [F]. Aucune migration ultérieure ne modifie de lignes de mouvements [F] |
| Base vierge | `migrate` déroule les migrations par ordre de nom. Les nouveaux déclencheurs doivent être créés par **leur propre migration**, placée après `2026_12_17_000002` (colonnes `sens` et `inventaire_ligne_id`) [F]. **Point de conception :** `ProtectionsBase::creer()` est appelée par l'ancienne migration du 30-11. Ajouter simplement M-1 à `DECLENCHEURS` ferait créer M-1 trop tôt sur une base vierge. Il faut des groupes de déclencheurs, chaque migration gérant les siens [R] |
| Base déjà initialisée | Seule la nouvelle migration s'exécute ; `DROP IF EXISTS` puis `CREATE` sont rejouables [F/R] |
| Remise en arrière | Le `down()` de la nouvelle migration ne doit supprimer que ses déclencheurs. Aujourd'hui, `ProtectionsBase::supprimer()` supprime toute la liste [F] |
| Tests existants touchés | `AnomaliesFinalesTest` (l. 296 et 299 : modification de `updated_at`, origine vide renseignée) et `DiagnosticCoherenceStockTest::test_base_sans_article` (vidage de `mouvement_stocks`) [F] |
| Limites | Cascades et `TRUNCATE` non couverts (d'où M-2 et les privilèges) ; `mouvement_stocks.user_id ON DELETE SET NULL` modifie un mouvement sans déclencheur. La règle Q9 (aucun compte porteur de mouvements supprimé) le couvre [F] |

### D.2 M-2 : passage en RESTRICT

| Contrainte (nom réel lu dans `gestok_test`) | Règle actuelle [F] | Créée par | Impact applicatif [F] |
|---|---|---|---|
| `mouvement_stocks_article_id_foreign` | CASCADE | `2026_05_27_004247` | Aucun : l'application ne supprime jamais un article (archivage), et H2d refuse déjà la suppression Eloquent d'un article qui a des mouvements (D-2) |
| `articles_categorie_id_foreign` | CASCADE | `2026_04_14_173341` | Aucun : `CategorieController::destroy` archive |
| `articles_type_article_id_foreign` | CASCADE | `2026_07_28_235701` (posée sous condition, nom vérifié par `contrainteTypeArticleExiste()`) | Aucun : `TypeArticleController::destroy` archive |

**Points d'attention :**
- **Contrôle des lignes existantes.** L'ajout de la contrainte vérifie les lignes existantes. Sur une base neuve, aucun orphelin n'est possible ; sur une base existante, la migration échouerait au lieu de laisser une incohérence. Une requête de contrôle des orphelins est à prévoir avant le déploiement (P-D8) [R].
- **Tests :** ceux qui suppriment un article (`H2c4…`, `H2c0ReferenceEcrituresTest`) le font avec `FOREIGN_KEY_CHECKS=0` et ne sont pas touchés [F].

**Restent en CASCADE, hors du périmètre de M-2 [F] :**
- `article_commande.article_id` et `article_demande.article_id` : la suppression SQL d'un article efface ses lignes de commande et de demande ;
- `mouvement_stocks.user_id` : en SET NULL.

---

## E. Procédure de déploiement recommandée [R] (non exécutée)

**Avant le déploiement, sur la cible :**
1. Identifier le moteur et la version (`SELECT VERSION();`), la journalisation binaire et `log_bin_trust_function_creators` (`SELECT @@log_bin, @@log_bin_trust_function_creators;`).
2. Identifier le compte de déploiement et ses droits (`SHOW GRANTS FOR CURRENT_USER();`). Il doit avoir `TRIGGER`, `ALTER` et `REFERENCES`, plus `SUPER` (ou l'équivalent MariaDB) **ou** l'accord de l'administrateur pour `log_bin_trust_function_creators = 1` le temps de la migration.
3. Faire une sauvegarde complète avec les déclencheurs (`mysqldump --single-transaction --routines --triggers`), puis **tester la restauration** sur un serveur distinct.
4. Lancer `php artisan gestok:verifier-prerequis` et `php artisan migrate:status`.
5. Relever l'état initial avec `php artisan gestok:verifier-protections-base`.
6. Base existante seulement : requêtes de contrôle des orphelins sur les trois relations de M-2, en lecture seule.

**Déploiement :**

7. `php artisan migrate --force`, uniquement avec votre autorisation (l'option `--force` est exigée quand `APP_ENV=production`).

**Après le déploiement :**

8. `php artisan gestok:verifier-protections-base` doit renvoyer **0**. Étendue en H2e-1, la commande devrait aussi vérifier le contenu des déclencheurs H2e et la règle `RESTRICT` des trois contraintes.
9. Contrôler la colonne `DEFINER` dans `information_schema.TRIGGERS` : ce doit être le compte technique durable.
10. Rétablir `log_bin_trust_function_creators` s'il a été modifié.
11. Vérification fonctionnelle, sur la préproduction de préférence : une réception, une livraison, une mise au rebut et une validation d'inventaire réussissent. Une modification SQL directe d'un mouvement de test est refusée.

**En cas d'échec :**

12. `php artisan migrate:rollback --step=N` sur les seules migrations H2e (retour à CASCADE, suppression des déclencheurs H2e), ou restauration de la sauvegarde.

**Documentation :** ajouter les étapes 5, 8 et 9 à `PROCEDURE_MISE_A_JOUR_GESTOK.md` lors de H2e.

---

## F. État de préparation de GESTOK à la production

| Domaine | Terminé | Partiel | Reste à faire | Preuves | Risques |
|---|---|---|---|---|---|
| 1. Architecture et configuration | Laravel 10, configuration par `.env`, fuseau `Africa/Ouagadougou`, contrôle des prérequis (`intl`, migrations) | Modèles `.env` orientés développement (`debug` actif, `file`, `sync`) | Fichier de configuration de production (`APP_ENV=production`, `APP_DEBUG=false`, `SESSION_SECURE_COOKIE` si HTTPS, journal) ; moteur et version | `config/*.php`, `.env.example`, `VerifierPrerequis.php` | `debug` actif en production : fuite d'informations |
| 2. Base de données et migrations | Migrations additives et documentées ; déclencheurs de l'anomalie D tolérants | Protections en base : 2 déclencheurs seulement ; absents sous MySQL 8 sans privilège | H2e (M-1, M-2) ; procédure de privilèges ; vérification ajoutée à la procédure | `database/migrations`, `ProtectionsBase.php`, rapport H2a MySQL 8 | Protections silencieusement absentes ; moteur cible inconnu |
| 3. Authentification, rôles, permissions | Breeze, changement de mot de passe imposé, secrets d'installation, détection des mots de passe exposés, 10 rôles Spatie, non-auto-validation de l'inventaire | 1 test Breeze en échec (`test_users_can_logout`) jamais analysé | Lot K (continuité des rôles) ; analyse de l'échec de déconnexion | `INSTALLATION_SECRETS.md`, `RolesAndPermissionsSeeder`, suites de tests | Blocage si un rôle n'a qu'un titulaire (E-04, lot K) |
| 4. Commandes et circuits de validation | Circuits de demandes et de commandes, journaux, remplacements temporaires | — | Lot I : solder et annuler une commande (E-02) | `RAPPORT_LOTS_A_D_GESTOK.md` ; aucun code de clôture trouvé | Commandes validées impossibles à clore |
| 5. Stocks et mouvements | Registre central (H2c), gardes Eloquent (H2d), paramétrage sécurisé (H2b), rebut transactionnel, diagnostic de cohérence (H2a) | Chronologie : seul le plancher lié au comptage d'inventaire existe | H3 (D-02) ; H2e ; décision sur H2f et P-D3 | Rapports H2a à H2d ; `CommandeController` (date de réception `required\|date`) | **C-03 critique : une réception antidatée réécrit le CMUP des périodes passées** |
| 6. Inventaires et CMUP | Module Inventaire (D-01a à D-01c), ajustements signés valorisés et présentés à part, coût du stock initial figé | D-01d : état d'inventaire PDF et Excel absent (I-06) ; H4 sans lot formel | Confirmer H4 ; décider D-01d | `RAPPORT_REVUE_FINALE_INVENTAIRE.md`, `Valorisation.php` | CMUP fiable seulement une fois H3 en place |
| 7. Journalisation et traçabilité | Journaux des demandes, commandes, inventaires, rôles, supérieurs, entités ; journaux des corrections de coût et de stock initial | Journal applicatif `single` (pas de rotation par défaut) | Lot L (référentiels A-28, vue d'audit A-29, notifications A-30) | `historique_*`, `config/logging.php` | Modifications des référentiels non tracées |
| 8. Tests et moteurs | MariaDB : 1 204 tests (1 202 réussis) ; MySQL 8 : 1 197 sur 1 204, échecs connus | Aucune intégration continue | Exécution automatique ; traitement des 2 échecs Breeze ; tests sur la version de production | Rapports H2d (§ 13) | Version de production non testée |
| 9. Sauvegarde et restauration | — | Exemple `mysqldump --triggers` dans la procédure | Procédure de sauvegarde planifiée, rétention, **restauration testée** (y compris la clause `DEFINER`) | `PROCEDURE_MISE_A_JOUR_GESTOK.md` § 4 | Perte de données ; restauration impossible |
| 10. Déploiement et exploitation | Procédure de mise à jour, installation neuve, commandes de diagnostic en lecture seule | Pas de procédure de première mise en production consolidée | Procédure H2e (§ E) ; contrôle des protections ajouté à la procédure ; préproduction | `PROCEDURE_MISE_A_JOUR_GESTOK.md`, `INSTALLATION_SECRETS.md` | Étapes oubliées (déjà constaté : `intl`, migrations) |

**Sécurisation et exploitation, à distinguer des fonctionnalités métier :**
- H2e ;
- les procédures de sauvegarde et de restauration ;
- la configuration de production ;
- les informations sur l'environnement cible ;
- l'intégration continue.

Ce sont des prérequis d'exploitation, pas de nouveaux chantiers fonctionnels.

---

## G. Fonctionnalités métier encore à terminer

Toutes figurent déjà dans la feuille de route version 2 (§ 9) ou dans le diagnostic H2 (§ 9). Aucun nouveau chantier n'est proposé ici.

| Lot | Contenu | État [F] | Source |
|---|---|---|---|
| **H3** (D-02) | Plancher complet, bornes des dates, date de commande, ordre déterministe | Plancher lié au comptage seulement | FdR §§ 2.3 et 9 ; `PlancherComptage.php` |
| **H2f** | Inventaire général de reprise | À confirmer (base neuve) | Diag H2, § 9 |
| **D-01d** | État d'inventaire PDF et Excel ; indicateurs | Absent (I-06) | Revue finale de l'inventaire |
| **H4** | Valorisation et états des ajustements | Réalisé en grande partie (C-B) ; à confirmer | FdR § 9 ; `Valorisation.php` |
| **I** | Clôture des commandes | À réaliser | FdR § 9 (A-18 à A-21 ouverts) |
| **J** | Archivage des services et départements | À réaliser : `ServiceController` et `DepartementController` font encore `delete()` | FdR § 9 (A-22) |
| **K** | Continuité des circuits de validation | À réaliser | FdR § 9 (A-24 à A-26) |
| **L** | Traçabilité et notifications | À réaliser | FdR § 9 (A-27 à A-32) |

**Recommandation documentée :** l'audit fonctionnel global (§ 1 et § 10) recommande de ne pas mettre en production avant les lots **H** (intégrité du stock, donc H3 compris) et **I** [F].

---

## H. Risques et prérequis bloquants

**Bloquants pour le déploiement de H2e :**
1. Moteur, version et hébergement de production inconnus [F].
2. Privilège requis pour les déclencheurs sous journalisation binaire, ou accord pour `log_bin_trust_function_creators` [F en MySQL 8 ; H en MariaDB].
3. Compte propriétaire durable des déclencheurs non défini [R].
4. Vérification des protections absente de la procédure de mise à jour [F].
5. Version de production éventuellement trop ancienne (MySQL < 5.7.2 ou MariaDB < 10.2.3) : un second `BEFORE UPDATE` serait impossible [H]. Il faudrait alors fusionner les déclencheurs.

**Bloquants pour la mise en production de GESTOK** (selon la recommandation documentée et la feuille de route) :
1. H3 non réalisé : anomalie C-03 critique.
2. Lot I non réalisé.
3. Suppression physique des services et départements (lot J, anomalie E-03) [F].
4. Sauvegarde et restauration non éprouvées.
5. Configuration de production non établie (`debug`, sessions, journal).

**Non bloquants, mais à traiter :**
- les 2 échecs Breeze, dont celui de la déconnexion, jamais analysé ;
- l'absence d'intégration continue ;
- les cascades hors M-2 (`article_commande`, `article_demande`, `user_id`).

---

## I. Décisions qui nécessitent votre accord

| # | Décision |
|---|---|
| 1 | Communiquer le moteur, la version, l'hébergement et le compte de déploiement de production, ou désigner qui les fournit |
| 2 | Choix du mécanisme sous journalisation binaire : compte technique avec le privilège requis, **ou** `log_bin_trust_function_creators = 1` le temps de la migration |
| 3 | Compte propriétaire des déclencheurs : compte technique dédié et durable |
| 4 | Comportement si les déclencheurs ne peuvent être créés : garder la tolérance actuelle (avertissement et vérification) ou faire échouer le déploiement en production |
| 5 | Ajout de `gestok:verifier-protections-base` à la procédure de mise à jour, et éventuellement à `gestok:verifier-prerequis` |
| 6 | Validation définitive du périmètre H2e (M-1 option A ou B ; M-2 sur trois relations ; M-3 non retenu) et sort des cascades hors périmètre |
| 7 | Conditions de la mise en production : appliquer la recommandation de l'audit global (H, dont H3, et I avant la production) ou l'aménager |
| 8 | Confirmation de l'ambiguïté du § A.3 (une installation de production antérieure existe-t-elle ?) |

---

## J. Recommandation pour la suite [R]

1. **H2e-0 est terminé pour ce qui relève du dépôt.** Il ne pourra être conclu côté production qu'avec les informations du § A.3 (décision I-1).
2. **H2e-1 et les suivantes peuvent être développées et testées** sur MariaDB 10.11 et MySQL 8.0, avec, si le périmètre est validé :
   - les groupes de déclencheurs ;
   - l'extension de la vérification ;
   - M-1 et M-2.

   Leur **déploiement en production** reste conditionné aux décisions I-1 à I-5.
3. **Ensuite, H3 (D-02)**, prérequis documenté de la mise en production. Puis les lots I et J, selon la feuille de route.

---

## Garanties de cette mission

- **Seul fichier ajouté :** ce rapport. Aucun autre fichier n'a été créé ni modifié.
- **Bases de données :**
  - aucune connexion à une base de production ;
  - lecture seule de `information_schema` et des variables de la base de test locale ;
  - le service MariaDB local a été démarré pour cette lecture, sans aucune modification.
- **Aucune modification de configuration, de serveur, de déclencheur ni de contrainte.**
- **Git :** aucun commit, push, merge ni rebase. Branche et HEAD inchangés (`f492cc6`).

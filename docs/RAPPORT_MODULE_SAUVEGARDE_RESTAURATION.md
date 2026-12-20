# GESTOK — Rapport de réalisation : module de sauvegarde et de restauration

Date : 20/12/2026. Branche : `feature/gestok-finalisation-globale-dec2026` (base `f14bf9c`). Commit et push autorisés explicitement le 20/12/2026, **après** correction et validation des deux écarts H2c-7 (§ 6) ; aucun merge, aucune PR, aucun déploiement.

Références : [`SAUVEGARDE_RESTAURATION_GESTOK.md`](SAUVEGARDE_RESTAURATION_GESTOK.md) (référence technique), [`SECURITE_CLES_CHIFFREMENT_GESTOK.md`](SECURITE_CLES_CHIFFREMENT_GESTOK.md), [`PROCEDURES_RESTAURATION_INCIDENTS_GESTOK.md`](PROCEDURES_RESTAURATION_INCIDENTS_GESTOK.md), captures dans [`sauvegardes-captures/`](sauvegardes-captures/).

---

## 1. Périmètre et règles respectées

- **Base de production `ges_stock` : aucune connexion, aucune opération.** Tous les essais ont eu lieu sur des serveurs de test isolés : MariaDB 10.11.14 (`gestok_test`) et MySQL 8.0.33 jetable (`gestok_h2a_test`, base temporaire `gestok_ui_test` supprimée après usage).
- Le client MySQL 8.0.33 (`mysqldump`, `mysql`) a été installé dans un environnement jetable **hors du dépôt** (décision Q1) ; aucune dépendance Composer ou npm n'a été ajoutée.
- Fichier `tests/Feature/Etats/H4ClotureEtatsAjustementsTest.php` : intact (empreinte SHA-256 vérifiée au début et à la fin), non suivi, exclu de tout commit.
- Règles métier inchangées : `RegistreStock`, CMUP, rôles et permissions existants, séparation des responsabilités, journaux existants, protections de la base. Aucun droit implicite pour SuperAdmin (testé).

## 2. Décisions appliquées

| Décision | Mise en œuvre |
|---|---|
| Q1 — client MySQL 8 jetable | Installé dans le répertoire de travail temporaire (micromamba, conda-forge) ; configuré uniquement dans la configuration PHPUnit de test MySQL 8. |
| Q2 — même serveur, préfixe `gestok_restauration_` | Contrôles avant toute création : préfixe exact et nom valide ; base cible ≠ base active (configuration, connexion effective et variable du processus, sans tenir compte de la casse) ; base cible inexistante ; compte technique dédié **distinct** du compte applicatif ; aucune instruction sur la base active (création et import par la connexion du compte de restauration, contrôles dans un processus séparé connecté à la seule base restaurée). |
| Q3 — `DEFINER` : refus par défaut, option explicite | Refus avant création si le propriétaire n'existe pas ou si le compte ne peut pas le reprendre (y compris `SYSTEM_USER` et journalisation binaire sous MySQL 8). Option `--reconstituer-declencheurs` / case de la demande : import sans les déclencheurs, `ProtectionsBase::installerDeclencheursObligatoires()`, vérification de présence **et de fonctionnement**, journal `declencheurs_reconstitues` (propriétaires avant/après). L'option doit faire partie de la demande approuvée : elle ne peut pas être ajoutée à l'exécution. |
| Q4 — suppression des bases d'essai | Préfixe `gestok_essai_` ; suppression seulement si cette exécution a créé la base et l'a enregistrée (`base_creee`), type essai, non conservée, pas déjà supprimée, préfixe exact, ≠ base active ; journal `base_essai_supprimee`. Jamais sur la seule foi du nom. |
| Q5 — pas de gestion fonctionnelle des clés | libsodium XChaCha20-Poly1305 en flux + HMAC-SHA256 du manifeste ; une clé de 32 octets dans un fichier protégé ; prérequis, configuration et conséquences d'une perte de clé documentés. |

## 3. Réalisations effectives

### 3.1 Fichiers créés

| Domaine | Fichiers |
|---|---|
| Configuration | `config/sauvegardes.php` ; variables ajoutées (vides) à `.env.example` |
| Migrations | `2026_12_21_000001_creer_le_module_de_sauvegarde` (7 tables), `2026_12_21_000002_creer_les_roles_de_sauvegarde` (2 rôles, 3 permissions, attribués à personne) |
| Modèles | `Sauvegarde`, `SauvegardePolitique`, `SauvegardeParametres`, `SauvegardeVerification`, `RestaurationDemande`, `Restauration`, `HistoriqueSauvegarde` (immuable) |
| Services (`app/Sauvegardes`) | `StockageSauvegardes`, `Verrou`, `CleSauvegarde`, `ArchiveChiffree`, `ManifesteSauvegarde`, `MoteurBase`, `ProcessusExterne`, `GestionnaireSauvegardes`, `VerificationSauvegarde`, `RetentionSauvegardes`, `PlanificationSauvegardes`, `PlanificateurSauvegardes`, `RestaurationBase`, `InventaireSauvegardes`, `EtatSauvegardes`, `AlertesSauvegardes`, `JournalSauvegardes`, exceptions |
| Commandes | `gestok:sauvegarde:{creer,lister,verifier,purger,inventorier,planificateur}`, `gestok:restauration:{valider,executer,essai}`, commande interne cachée `gestok:restauration:controle-cible` |
| Interface | 3 contrôleurs (`app/Http/Controllers/Sauvegardes`), 20 routes `sauvegardes.*`, 14 vues et vues partielles (`resources/views/sauvegardes`) : tableau de bord, historique, fiche, journal, politiques et réglages, restaurations (liste, demande, fiche, décision) |
| Tests | `tests/Feature/Sauvegardes/{MoteurSauvegardeTest,ServicesSauvegardeTest,InterfaceSauvegardeTest}.php`, `tests/Support/EnvironnementSauvegarde.php` |
| Documentation | les trois documents cités en tête, le présent rapport, 5 captures |

### 3.2 Fichiers existants modifiés

| Fichier | Modification |
|---|---|
| `app/Autorisation/Capacites.php` | 8 capacités du module, toutes `role_et_permission` ; `consulter-sauvegardes` en lecture. |
| `database/seeders/RolesAndPermissionsSeeder.php` | Les 3 permissions du module sont exclues de l'attribution « toutes permissions » au SuperAdmin. |
| `app/Audit/JournalAudit.php` | Domaine « Sauvegardes et restaurations » (lecture de `historique_sauvegardes`). |
| `app/Console/Kernel.php` | `gestok:sauvegarde:planificateur` chaque minute, sans chevauchement. |
| `app/Policies/UserPolicy.php` | Les 10 colonnes du module qui désignent un utilisateur rejoignent `REFERENCES_HISTORIQUES` (règle U-8 : un compte qui a agi dans le module est désactivé, jamais supprimé). |
| `app/Console/Commands/VerifierPrerequis.php` | Les deux nouveaux rôles dans la liste des rôles attendus (avertissement seulement). |
| `routes/web.php`, `resources/views/partials/public/sidebar.blade.php` | Routes du module ; entrée « Sauvegardes » visible avec `consulter-sauvegardes` uniquement. |
| `resources/views/users/partials/roles.blade.php` | Description des deux rôles dans le formulaire des comptes. |
| `tests/Feature/Stock/H2c7EcrituresHorsRegistreTest.php` | Exception **nominative** pour la sonde des déclencheurs, limitée à une instruction exacte dans un seul fichier, avec contre-épreuve (§ 6, validée). |
| `docs/PROCEDURE_MISE_A_JOUR_GESTOK.md` | Renvoi vers le module pour la sauvegarde préalable (les instructions manuelles restent). |

### 3.3 Fonctionnalités

- Sauvegardes manuelles (interface, mise en file ; commande) et automatiques (politiques multiples quotidiennes, hebdomadaires, mensuelles ; rattrapage unique ; une seule opération à la fois).
- Chiffrement authentifié obligatoire, compression, rien en clair sur le disque, écriture temporaire puis renommage atomique, droits 0600, identifiants de base transmis par fichier 0600 éphémère.
- Manifeste signé ; inventaire reconstruisant le catalogue depuis le disque.
- Vérifications standard et complète ; statut « Vérifiée » seulement après les deux.
- Rétention par jour, semaine, mois, durée maximale ; conservation des manuelles ; minimum de sauvegardes vérifiées ; protections ; purge simulée par défaut.
- Restauration vers une base neuve, circuit demande → approbation distincte → exécution technique → contrôles → rapport ; restauration d'essai avec suppression encadrée.
- Clôture des opérations interrompues (processus arrêté), nettoyage des temporaires.
- Tableau de bord et alertes (journal + notifications des exploitants), avertissement permanent « même disque ».
- Journal immuable, intégré au journal d'audit.

## 4. Tests exécutés et résultats

### 4.1 Tests du module (54 tests) et garde-fou H2c-7 (4 tests)

| Fichier | Tests | Contenu |
|---|---:|---|
| `MoteurSauvegardeTest` | 23 | Chaîne **réelle** (outil d'export du moteur, processus séparés) : sauvegarde chiffrée vérifiée et tracée, contenu du dump déchiffré, échec de configuration enregistré et alerté, verrou ; intégrité (bit modifié, empreinte recalculée, manifeste falsifié, troncature, mauvaise clé) ; essai complet et suppression de la base ; essai conservé ; restauration approuvée dans une base neuve **sans modifier la base active** ; base existante jamais écrasée ; propriétaire sans droit refusé ; propriétaire inexistant refusé puis reconstitution explicite tracée ; reconstitution non approuvée refusée ; **sauvegarde dépourvue des déclencheurs obligatoires : restauration en échec, données inchangées** ; aucun mouvement : « non vérifiable », jamais « conforme » ; MySQL : `SYSTEM_USER` exigé, journalisation binaire ; inventaire ; planificateur (file, politique, rattrapage unique, restauration approuvée) ; commandes en simulation par défaut. |
| `ServicesSauvegardeTest` | 20 | Rétention (politique, purge appliquée, protection, minimum, usage, jour/semaine/mois/durée, manuelles), suppression motivée, planification, règles de saisie, emplacements de stockage refusés, espace insuffisant, clé (droits, format, chemin), clé jamais exposée, base active refusée, circuit et séparation des responsabilités, sauvegarde non vérifiée, compte dédié, contrôle de la cible, suppression d'essai jamais sur le préfixe, filtrage des déclencheurs, clôture des opérations interrompues. |
| `InterfaceSauvegardeTest` | 11 | Aucun accès pour SuperAdmin, Admin, Consultant, JournalAudit, Gestionnaire ; permission sans rôle insuffisante ; pages de l'exploitant ; approbateur (consultation et décision seulement) ; auto-approbation refusée en cas de cumul des rôles ; noms invalides ; mise en file sans export par le web ; vérification, protection, suppression ; politiques et réglages ; aucune route de téléchargement ni d'exécution ; domaine du journal d'audit. |

| Serveur | Résultat |
|---|---|
| MariaDB 10.11.14 (`gestok_test`) | Module + H2c-7 : **58 tests, 0 échec, 2 ignorés** (cas propres à MySQL 8, motif affiché), 583 assertions. |
| MySQL 8.0.33 (`gestok_h2a_test`, client 8.0.33 jetable) | Module + H2c-7 : **58 tests, 0 échec, 0 ignoré**, 589 assertions. |

### 4.2 Suites complètes (hors H4)

Exécutées **en dernier**, après les corrections H2c-7 validées le 20/12/2026, sur l'état final du code (H4 exclu, conformément à la consigne) :

| Serveur | Tests | Résultat | Durée |
|---|---:|---|---:|
| MariaDB 10.11.14 — `gestok_test` | 1 509 | **0 échec**, 2 ignorés (les deux cas propres à MySQL 8, motif affiché), 13 127 assertions | 9 min 13 s |
| MySQL 8.0.33 — `gestok_h2a_test`, client 8.0.33 jetable | 1 509 | **0 échec, 0 ignoré**, 13 133 assertions | 19 min 25 s |

Une première exécution complète sur MariaDB avait révélé **deux régressions**, corrigées puis revérifiées : le garde-fou U-8 (comptes avec historique) et le garde-fou H2c-7 (écritures de stock), voir § 5. Les 52 tests du module ont aussi été exécutés seuls sur chaque serveur avant les suites complètes.

### 4.3 Autres vérifications

- Format d'archive (script hors dépôt) : 10 Mo de SQL → 2,77 Mo ; empreinte et contenu identiques après déchiffrement ; altération d'un bit, troncature et mauvaise clé détectées.
- Interface contrôlée dans un navigateur (Chromium) sur une base jetable MySQL 8 : tableau de bord, historique, fiche, politiques, formulaire de politique, restaurations, demande, journal, décision de l'approbateur (captures).
- `php artisan list gestok`, `schedule:list`, `route:list --path=sauvegardes` : commandes, tâche planifiée et routes présentes ; routes sous `auth`, `force.password.change` et `can:consulter-sauvegardes`.
- Aucune base `gestok_restauration_*` ou `gestok_essai_*` ne subsiste sur les serveurs de test après les suites ; variable `log_bin_trust_function_creators` rétablie à sa valeur initiale.

### 4.4 Non exécuté

- Rien sur la production ni sur son moteur réel (inconnu).
- Pas d'essai avec une base de taille réelle (les volumes testés sont ceux des jeux de test) : durée d'export et d'import, espace nécessaire et délai `GESTOK_SAUVEGARDE_DELAI` à mesurer lors de la recette.
- Pas d'essai sous MariaDB avec journalisation binaire active, ni sous MySQL 8.2 et plus (`SET_ANY_DEFINER`), ni d'une version d'outil plus récente que le serveur.
- Pas d'essai d'une vraie tâche cron (le planificateur a été exécuté par la commande, pas par `schedule:run` déclenché par cron).
- Pas de test de charge ni d'interruption réelle d'un processus d'export (le cas est couvert par la clôture des opérations interrompues, testée par simulation).

## 5. Difficultés rencontrées et traitement

| Constat (en test) | Traitement |
|---|---|
| Appel d'une méthode inexistante `ProtectionsBase::noms()` dans la vérification complète. | Remplacé par la liste `DEFINITIONS` ; détecté par le premier essai réel. |
| Nom des bases d'essai trop long (41 caractères de suffixe). | Suffixe porté à 44 caractères (64 au total, limite des moteurs). |
| `gestok:continuite` signale l'organisation de la source (rôles sans titulaire), reproduite fidèlement. | Classée en **observation** informative, distincte des anomalies. |
| MariaDB : sans `SET USER`, l'import échoue au milieu. | Contrôle préalable des droits : refus avant création. |
| MySQL 8 : `SYSTEM_USER` exigé pour reprendre `root` comme propriétaire ; journalisation binaire active avec `log_bin_trust_function_creators = 0` : `SUPER` exigé. | Contrôles préalables, messages explicites, documentation des droits ; tests dédiés. |
| La sonde de fonctionnement des déclencheurs est détectée par le garde-fou H2c-7 (aucune écriture de stock hors `RegistreStock`). | Exception nominative et dénombrée (voir § 6). |
| Comptes ayant agi dans le module non couverts par la règle U-8. | Colonnes ajoutées à `REFERENCES_HISTORIQUES`. |
| Opérations restées « en cours » après l'arrêt d'un processus. | Clôture par le planificateur (verrou libre, délai de garde), sans suppression de base. |

## 6. Points validés

1. **Exception au garde-fou H2c-7 — validée le 20/12/2026, sous conditions, appliquées ainsi :**
   - limitée au seul fichier `RestaurationControleCible.php`, et à la **seule instruction** qui contient exactement les deux sondes `UPDATE mouvement_stocks SET id = id WHERE id = ?` et `DELETE FROM mouvement_stocks WHERE id = ?`, sans aucune autre écriture. Toute autre détection dans ce fichier (création ou suppression large de mouvement, écriture du stock d'un article…), ou ces sondes dans un autre fichier, fait échouer le contrôle. Une contre-épreuve le démontre (`test_exception_des_sondes_strictement_limitee`, 8 cas refusés). Le garde-fou général est inchangé pour tous les autres fichiers ;
   - sondes exécutées seulement après une nouvelle vérification que la connexion vise la base restaurée attendue (préfixe du module, ≠ base active), dans une transaction **toujours annulée** ;
   - un déclencheur qui ne bloque pas l'opération, un déclencheur obligatoire absent ou non conforme, une reconstitution impossible ou des contrôles impossibles constituent une **défaillance critique** : la restauration est en **échec** (« Base restaurée non conforme »), jamais « Réussie avec anomalies » ;
   - sans aucun mouvement dans la base restaurée : « non vérifiable » (observation), jamais « conforme ».
2. **Essai conservé en ligne de commande** (`--conserver`) — principe validé : réservé à l'administrateur du serveur (aucune route web), base neuve `gestok_essai_*` uniquement, base active refusée par les mêmes contrôles que toute restauration, opération entièrement journalisée.
3. **Exécution par le planificateur avec l'identité « Processus technique »** : le journal attribue la demande et la décision aux personnes, et l'exécution au processus technique.

## 7. Limites (V1)

Stockage sur le même disque ; pas de copie externe automatique ; pas de restauration dans la base active ; pas de basculement automatique ; pas de sauvegarde incrémentale ni de restauration à un instant donné ; même famille de moteur ; tables InnoDB uniquement ; `.env` et fichiers déposés non sauvegardés ; une opération à la fois. Détail : référence § 11.

## 8. Prérequis d'exploitation (à réaliser par l'équipe habilitée)

1. Identifier le moteur et la version du serveur de production, puis installer l'outil d'export et le client **de la même famille**, de version égale ou supérieure.
2. Appliquer les deux migrations, après sauvegarde vérifiée de la base, selon la procédure de mise à jour.
3. Créer le répertoire de stockage (0700, hors de l'application), puis la clé (0600, hors de l'application) et sa **copie externe** séparée.
4. Renseigner `.env` (`GESTOK_SAUVEGARDE_CHEMIN`, `GESTOK_SAUVEGARDE_CLE_FICHIER`, `GESTOK_RESTAURATION_DB_*`), puis `php artisan config:clear`.
5. Créer le compte technique de restauration et lui accorder les droits : bases préfixées, lecture de `mysql.user`, et, pour reprendre le propriétaire des déclencheurs, `SET USER` / `SET_USER_ID` (+ `SYSTEM_USER`, `mysql.global_grants`) ; avec journalisation binaire, `SUPER` ou `log_bin_trust_function_creators = 1` le temps de la restauration.
6. Installer la tâche cron `schedule:run` sous l'utilisateur de l'application.
7. Attribuer **ExploitantSauvegarde** et **ApprobateurRestauration** à deux personnes distinctes.
8. Créer les politiques. Puis, avant mise en service : une sauvegarde manuelle, une restauration d'essai réussie, une restauration approuvée de bout en bout, une copie externe, et la répétition de la reprise après perte du serveur sur un serveur de test.

## 9. État du dépôt

- Branche `feature/gestok-finalisation-globale-dec2026`, base `f14bf9c` ; commit et push de cette seule branche après validation (aucun merge, aucune PR, aucun déploiement).
- `main` `123d6c1`, `origin/develop` `5d0aaf4`, `feature/etats-stock-cmup` `23ef22e` : inchangées.
- 82 fichiers : 12 fichiers suivis modifiés (dont `.env.example` et `docs/PROCEDURE_MISE_A_JOUR_GESTOK.md`) et 70 fichiers nouveaux (module, tests, documentation, captures).
- `tests/Feature/Etats/H4ClotureEtatsAjustementsTest.php` : SHA-256 `cce89058db9323746d649c2f805fcda653570ac4bd06e5459dfe44f11e6314ed` identique au début et à la fin, toujours **non suivi**.
- `.env` : ni lu ni modifié.
- Serveurs de test : aucune base `gestok_restauration_*`, `gestok_essai_*` ni `gestok_ui_test` restante ; `log_bin_trust_function_creators` = 0 (valeur initiale) ; le compte `gestok_restau_test` existe sur les deux serveurs de test **uniquement** (créé par les tests, limité aux bases préfixées).

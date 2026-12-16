# GESTOK : validation de H2a sur une base vierge MySQL 8

| | |
|---|---|
| **Date** | 16-12-2026 |
| **Branche** | `feature/etats-stock-cmup` (base `6433588`), modifications **non commitées** |
| **Objet** | Valider `gestok:stock:diagnostic-coherence` sur une base vierge MySQL 8, avec des scénarios contrôlés |
| **Base utilisée** | `gestok_h2a_validation`, **MySQL 8.0.33** (`@@version_comment = conda-forge`) |
| **Mode SQL** | `ONLY_FULL_GROUP_BY, STRICT_TRANS_TABLES, NO_ZERO_IN_DATE, NO_ZERO_DATE, ERROR_FOR_DIVISION_BY_ZERO, NO_ENGINE_SUBSTITUTION` (défaut MySQL 8) |
| **Pièces jointes** | `docs/h2a-validation-mysql8/` (jeu de test, résultats attendus, CSV produits, sortie console, journal SQL, comparaison, contre-épreuves) |

---

## 1. Synthèse

- **Scénarios** : 13 articles et 13 mouvements, couvrant les 12 cas demandés et un cas complémentaire (registre négatif actuel). Les résultats attendus ont été **écrits avant l'exécution** (`resultats_attendus.csv`, `synthese_attendue.csv`).
- **Conformité totale** : **253 vérifications, 0 écart**.
  - 13 articles × 18 colonnes de calcul ;
  - les 16 indicateurs de la synthèse ;
  - les mouvements signalés ;
  - le format des deux CSV.
- **Lecture seule prouvée par trois moyens indépendants** :
  1. sommes de contrôle `CHECKSUM TABLE … EXTENDED` des **35 tables**, identiques avant et après ;
  2. **journal général MySQL** : le compte `diagnostic` n'a exécuté que des réglages de session, deux `SELECT`, `SET TRANSACTION READ ONLY`, `START TRANSACTION` et `ROLLBACK`, **sans aucune instruction d'écriture** ;
  3. compte `diagnostic` limité à `SELECT` : une écriture tentée est refusée par le serveur (`ERROR 1142`).
- **`--exiger-lecture-seule`** : il accepte le compte `diagnostic` et refuse le compte de préparation, qui dispose de droits d'écriture (code de sortie 1).
- **Tests automatisés** :
  - MySQL 8.0.33 : **160/160** (H2a, module Inventaires, états) ;
  - MariaDB 10.11 : suite complète **1 079/1 081**, les 2 échecs étant les échecs historiques identifiés au § 6.3.
- **Aucun défaut H2a constaté** : aucune modification de code dans cette intervention.

---

## 2. Base de test et comptes

| Élément | Valeur |
|---|---|
| Serveur | Instance MySQL 8.0.33 **jetable**, installée sans privilèges dans le dossier temporaire de la session (paquet conda-forge), port 3308. Arrêtée en fin d'intervention |
| Base | `gestok_h2a_validation`, créée vide (0 table), `utf8mb4_unicode_ci` |
| Compte de préparation | `preparation@127.0.0.1` : tous les droits **sur cette seule base** ; migrations et chargement du jeu de test |
| Compte de diagnostic | `diagnostic@127.0.0.1` : `GRANT SELECT ON gestok_h2a_validation.*`, et rien d'autre (`SHOW GRANTS` : `USAGE` + `SELECT`) |
| Mots de passe | Fictifs, propres à l'instance jetable ; non reproduits ici |
| `.env` de l'application | **Non modifié** : base et compte désignés par des variables d'environnement sur la ligne de commande |
| Production | **Jamais utilisée** (GESTOK n'est pas encore en production) |

**Migrations** : les 42 migrations existantes ont été appliquées sur cette base de test uniquement, sans erreur ; 35 tables ont été créées. Aucune migration n'a été créée.

### Observation pour la première mise en production (hors H2a, non corrigée)

Sous MySQL 8, la journalisation binaire est active par défaut (`log_bin = 1`, `log_bin_trust_function_creators = 0`). Le compte applicatif n'a pas le privilège `SUPER` ; la migration `2026_11_30_000002` **n'a donc pas pu créer** les deux déclencheurs de protection (`mouvements_origine_immuable`, `demandes_interdire_suppression_si_mouvements`). Elle l'a toléré et signalé, comme le prévoit sa conception, et `php artisan gestok:verifier-protections-base` indique « ABSENT ».

**À prévoir lors du déploiement**, selon la procédure existante :
1. soit créer les déclencheurs avec un compte disposant du privilège requis ;
2. soit activer `log_bin_trust_function_creators = 1` le temps de la migration ;
3. puis contrôler avec `gestok:verifier-protections-base`.

Ce comportement est antérieur à H2a et sans effet sur le diagnostic.

---

## 3. Scénarios préparés, résultats attendus et obtenus

Jeu de test : `docs/h2a-validation-mysql8/jeu_de_test.sql`, chargé par le compte de préparation. Dates relatives au 16-12-2026.

Règle de signe (`MouvementStock::variation`, identique à la valorisation, aux états et au module Inventaires) :
- `ENTREE` + ;
- `SORTIE` et `REBUT` − ;
- `AJUSTEMENT` + ou − selon `sens` ;
- ancien `AJUSTEMENT` sans sens = 0.

| Code | Scénario | Données | Attendu : registre, écart, anomalies | Obtenu |
|---|---|---|---|---|
| S01 | Article sans mouvement | Initial 0, disponible 0 | 0, 0, aucune | **Conforme** |
| S02 | Stock initial, aucun mouvement | Initial 8, disponible 8 | 8, 0, aucune | **Conforme** |
| S03 | Réception et livraison normales | 0 + 20 (J−10) − 7 (J−5) ; disponible 13 | 13, 0, aucune | **Conforme** |
| S04 | Ajustement positif | 10 + 4 (sens +) ; disponible 14 | 14, 0, aucune ; 1 ajustement + (4) | **Conforme** |
| S05 | Ajustement négatif | 10 − 3 (sens −) ; disponible 7 | 7, 0, aucune ; 1 ajustement − (3) | **Conforme** |
| S06 | Disponible différent du registre | 5 + 5 ; disponible 15 | 10, **+5**, `ECART` | **Conforme** |
| S07 | Disponible négatif | Initial 0, disponible −3 | 0, **−3**, `ECART`, `PROJECTION_NEGATIVE` | **Conforme** |
| S08 | Stock initial négatif | −6 + 10 ; disponible 4 | 4, 0, `STOCK_INITIAL_NEGATIF`, `REGISTRE_NEGATIF_DANS_LE_TEMPS` (minimum −6, « ouverture ») | **Conforme** |
| S09 | Registre négatif à un moment, puis rétabli | 2 − 5 (J−7) + 10 (J−3) ; disponible 7 | 7, 0, `REGISTRE_NEGATIF_DANS_LE_TEMPS` (minimum −3 le J−7) | **Conforme** |
| S10 | Mouvement sans date | 5 + 3 (sans date) ; disponible 8 | 8, 0 ; registre des états 5 ; `MOUVEMENT_SANS_DATE` | **Conforme** |
| S11 | Mouvement futur | 5 + 6 (J+15) ; disponible 11 | 11, 0 ; registre des états 5 ; `MOUVEMENT_FUTUR` | **Conforme** |
| S12 | Ancien ajustement sans sens | 5, ajustement de 9 sans sens ; disponible 5 | 5, 0, `AJUSTEMENT_SANS_SENS` (ignoré) | **Conforme** |
| S13 | Registre négatif actuel (complémentaire) | 0 + 2 (J−5) − 6 (J−2) ; disponible 0 | −4, **+4**, `ECART`, `REGISTRE_NEGATIF`, `REGISTRE_NEGATIF_DANS_LE_TEMPS` (J−2) | **Conforme** |

Le détail colonne par colonne (18 colonnes calculées par article) figure dans `resultats_attendus.csv`. La comparaison automatique est dans `comparaison.txt`.

---

## 4. Résultats du diagnostic

### 4.1 Synthèse des 16 indicateurs (attendu = obtenu)

| Indicateur | Attendu | Obtenu |
|---|---|---|
| Articles examinés | 13 | 13 |
| Articles sans mouvement | 3 | 3 |
| Articles en écart (disponible ≠ registre) | 3 | 3 |
|   dont disponible > registre | 2 | 2 |
|   dont disponible < registre | 1 | 1 |
| Somme des écarts en valeur absolue | 12 | 12 |
| Stocks disponibles négatifs | 1 | 1 |
| Registres négatifs | 1 | 1 |
| Stocks initiaux négatifs | 1 | 1 |
| Registres devenus négatifs à un moment | 3 | 3 |
| Mouvements sans date (articles) | 1 (1) | 1 (1) |
| Mouvements futurs (articles) | 1 (1) | 1 (1) |
| Ajustements + (quantité) | 1 (4) | 1 (4) |
| Ajustements − (quantité) | 1 (3) | 1 (3) |
| Anciens ajustements sans sens | 1 | 1 |
| Articles présentant au moins une anomalie | 8 | 8 |

### 4.2 Articles signalés (console, tri par écart décroissant)

| Article | Libellé | Initial | Disponible | Registre | Écart | Anomalies |
|---|---|---|---|---|---|---|
| S06 | Disponible différent du registre | 5 | 15 | 10 | 5 | ECART |
| S13 | Registre négatif actuel | 0 | 0 | −4 | 4 | ECART, REGISTRE_NEGATIF, REGISTRE_NEGATIF_DANS_LE_TEMPS |
| S07 | Disponible négatif | 0 | −3 | 0 | −3 | ECART, PROJECTION_NEGATIVE |
| S08 | Stock initial négatif | −6 | 4 | 4 | 0 | STOCK_INITIAL_NEGATIF, REGISTRE_NEGATIF_DANS_LE_TEMPS |
| S09 | Registre négatif à un moment puis rétabli | 2 | 7 | 7 | 0 | REGISTRE_NEGATIF_DANS_LE_TEMPS |
| S10 | Mouvement sans date | 5 | 8 | 8 | 0 | MOUVEMENT_SANS_DATE |
| S11 | Mouvement futur | 5 | 11 | 11 | 0 | MOUVEMENT_FUTUR |
| S12 | Ancien ajustement sans sens | 5 | 5 | 5 | 0 | AJUSTEMENT_SANS_SENS |

Sortie complète : `docs/h2a-validation-mysql8/sortie_console.txt`.

### 4.3 Mouvements problématiques (`mouvements_signales.csv`)

| Mouvement | Article | Type | Quantité | Date | Anomalie |
|---|---|---|---|---|---|
| 9 | S10 | ENTREE | 3 | (aucune) | MOUVEMENT_SANS_DATE |
| 10 | S11 | ENTREE | 6 | 31-12-2026 | MOUVEMENT_FUTUR |

### 4.4 Les deux CSV

| Fichier | Contenu | Format vérifié |
|---|---|---|
| `docs/h2a-validation-mysql8/diagnostic_coherence.csv` | 13 lignes, 24 colonnes | BOM UTF-8, UTF-8 valide, séparateur `;`, accents corrects |
| `docs/h2a-validation-mysql8/mouvements_signales.csv` | 2 lignes, 10 colonnes | Idem |

**Ouverture dans un tableur.** Excel n'est pas disponible dans cet environnement. L'ouverture a été vérifiée par une **importation PhpSpreadsheet** (lecteur CSV, séparateur `;`, UTF-8), le moteur utilisé par les exports Excel de GESTOK : les 13 et 2 lignes et toutes les colonnes sont lues correctement, les accents compris. Le BOM UTF-8 et le séparateur `;` sont les réglages habituels d'Excel en français. Une **ouverture effective dans Excel par vous** reste conseillée pour confirmer.

---

## 5. Preuve de la lecture seule

| Contrôle | Résultat | Pièce |
|---|---|---|
| Sommes de contrôle `CHECKSUM TABLE … EXTENDED` des 35 tables, prises avant et après le diagnostic | **Identiques** | Comparaison effectuée en séance |
| Journal général MySQL activé pendant le diagnostic : toutes les instructions de la connexion `diagnostic` | `set names`, `set session sql_mode`, `SELECT CURRENT_USER()`, `SHOW GRANTS`, `SET TRANSACTION READ ONLY`, `START TRANSACTION`, `SELECT … articles`, `SELECT … mouvement_stocks`, `ROLLBACK`. **Aucune** instruction `INSERT`, `UPDATE`, `DELETE`, `ALTER`, `CREATE`, `DROP`, `TRUNCATE`, `REPLACE`, `GRANT`, `RENAME`, `LOAD` ni `LOCK` | `journal_requetes_diagnostic.txt` |
| Droits du compte `diagnostic` | `SELECT` seulement. `UPDATE` tenté : `ERROR 1142 … UPDATE command denied` | `contre_epreuves.txt` |
| `--exiger-lecture-seule` avec le compte de préparation (droits d'écriture) | Refus, « Exécution refusée », code 1 | `contre_epreuves.txt` |
| Valeur de contrôle après les essais | S06 : `stock_disponible = 15`, inchangé | `contre_epreuves.txt` |

Les deux instructions `set names` et `set session sql_mode` sont des réglages de la **session** posés par Laravel à la connexion ; elles ne touchent aucune donnée.

---

## 6. Tests automatisés

### 6.1 MySQL 8.0.33 (base de test jetable `gestok_h2a_test`)

| Ensemble | Résultat |
|---|---|
| `tests/Feature/Stock` (H2a : 7 tests) | 7/7 |
| `tests/Feature/Inventaire` (module Inventaires, correctif 3065 compris) | 85/85 |
| `tests/Feature/Etats` (états, CMUP, ajustements) | 68/68 |
| **Total** | **160/160** (1 909 assertions) |

### 6.2 MariaDB 10.11.14 (base de test `gestok_test`)

Suite complète : **1 081 tests, 8 737 assertions : 1 079 réussis, 2 échecs**. Ce sont les 2 échecs historiques ; les tests H2a déjà validés sur MariaDB sont conservés (7/7).

### 6.3 Les deux échecs historiques (non masqués)

| Test | Échec | Cause |
|---|---|---|
| `Tests\Feature\Auth\AuthenticationTest::test_users_can_logout` (l. 53) | `assertRedirect('/')` : la redirection après déconnexion n'est pas `/` | Test d'origine du kit Breeze, inchangé depuis le commit initial (`e8d3fd8`, 14-04-2026) ; l'application redirige ailleurs après la déconnexion |
| `Tests\Feature\ExampleTest::test_the_application_returns_a_successful_response` (l. 17) | `GET /` renvoie **404** au lieu de 200 | Test d'exemple d'origine du kit ; GESTOK ne sert pas de page sur `/` |

Ces deux échecs existaient avant le module Inventaires et avant H2a, à l'identique. **Aucune nouvelle régression** : le nombre de tests réussis augmente seulement des tests ajoutés.

---

## 7. Commandes exécutées

Les mots de passe des comptes jetables sont remplacés ici par `<fictif>`.

```bash
# Instance MySQL 8 jetable (dossier temporaire de la session)
mysqld --no-defaults --datadir=<temp>/data/db --socket=<temp>/data/sock --port=3308 --bind-address=127.0.0.1 --user=root --mysqlx=OFF &
```

```sql
CREATE DATABASE gestok_h2a_validation CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
CREATE USER 'preparation'@'127.0.0.1' IDENTIFIED BY '<fictif>';
GRANT ALL PRIVILEGES ON gestok_h2a_validation.* TO 'preparation'@'127.0.0.1';
CREATE USER 'diagnostic'@'127.0.0.1' IDENTIFIED BY '<fictif>';
GRANT SELECT ON gestok_h2a_validation.* TO 'diagnostic'@'127.0.0.1';
```

```bash
# Migrations existantes, base de test seulement (compte de préparation)
DB_HOST=127.0.0.1 DB_PORT=3308 DB_DATABASE=gestok_h2a_validation DB_USERNAME=preparation DB_PASSWORD=<fictif> php artisan migrate --force
```

```bash
# Jeu de test (compte de préparation)
mysql --default-character-set=utf8mb4 -h127.0.0.1 -P3308 -upreparation -p gestok_h2a_validation < docs/h2a-validation-mysql8/jeu_de_test.sql
```

```bash
# Diagnostic (compte en lecture seule, garde obligatoire)
DB_HOST=127.0.0.1 DB_PORT=3308 DB_DATABASE=gestok_h2a_validation DB_USERNAME=diagnostic DB_PASSWORD=<fictif> php artisan gestok:stock:diagnostic-coherence --exiger-lecture-seule --limite=50 --csv=docs/h2a-validation-mysql8/diagnostic_coherence.csv --mouvements-csv=docs/h2a-validation-mysql8/mouvements_signales.csv
```

Contrôles :
- `CHECKSUM TABLE <35 tables> EXTENDED`, avant et après ;
- `SET GLOBAL general_log = 1`, puis `0`, autour du diagnostic, par l'administrateur de l'instance jetable ;
- comparaison automatique (lecture des CSV par PhpSpreadsheet) contre `resultats_attendus.csv` et `synthese_attendue.csv` ;
- tests : `phpunit` (configuration MySQL 8 jetable) et `php artisan test` (MariaDB).

---

## 8. Fichiers

### 8.1 Créés par cette intervention

| Fichier | Rôle |
|---|---|
| `docs/RAPPORT_H2A_VALIDATION_MYSQL8.md` | Ce rapport |
| `docs/h2a-validation-mysql8/jeu_de_test.sql` | Jeu de test contrôlé (13 articles, 13 mouvements) |
| `docs/h2a-validation-mysql8/resultats_attendus.csv`, `synthese_attendue.csv` | Résultats attendus, écrits avant l'exécution |
| `docs/h2a-validation-mysql8/diagnostic_coherence.csv`, `mouvements_signales.csv` | **Les deux CSV produits** par le diagnostic |
| `docs/h2a-validation-mysql8/sortie_console.txt` | Sortie complète de la commande |
| `docs/h2a-validation-mysql8/journal_requetes_diagnostic.txt` | Instructions SQL du compte `diagnostic` (journal général) |
| `docs/h2a-validation-mysql8/comparaison.txt` | Comparaison attendu / obtenu (253 vérifications, 0 écart) |
| `docs/h2a-validation-mysql8/contre_epreuves.txt` | Écriture refusée au compte `diagnostic` ; garde `--exiger-lecture-seule` |

### 8.2 Modifiés

**Aucun.** Aucun défaut H2a n'ayant été trouvé, aucun fichier de code n'a été modifié.

### 8.3 Rappel des fichiers H2a (intervention précédente, toujours non commités)

- `app/Console/Commands/DiagnosticCoherenceStock.php` ;
- `tests/Feature/Stock/DiagnosticCoherenceStockTest.php`, `tests/Feature/Stock/DiagnosticCoherenceLectureSeuleTest.php` ;
- `tests/Feature/Inventaire/InventaireCorrectionsFinalesTest.php` (comparaison JSON indépendante de l'ordre des clés) ;
- `docs/RAPPORT_H2A_DIAGNOSTIC_COHERENCE.md`, `docs/RAPPORT_H2_DIAGNOSTIC_REGISTRE_STOCK.md`, `docs/PROCEDURE_MISE_A_JOUR_GESTOK.md`.

---

## 9. Anomalies restantes

| # | Point | Portée | Suite proposée |
|---|---|---|---|
| 1 | Déclencheurs de protection non créés sous MySQL 8 avec la journalisation binaire et un compte sans `SUPER` | Déploiement (antérieur à H2a) | Étape de la procédure de mise en production (§ 2) |
| 2 | Ouverture dans Excel non vérifiée directement (outil indisponible) | H2a, format | Vérification simple de votre côté sur les deux CSV fournis |
| 3 | Les 2 échecs historiques des tests du kit Breeze | Tests hérités | Hors périmètre ; à traiter dans un lot dédié si vous le souhaitez |

Aucune anomalie de calcul, de signe ou de lecture seule n'a été constatée.

---

## 10. Contraintes respectées

- **H2b, H2c, H2d, H2e et H2f non commencés** : pas de `RegistreStock`, pas de modification des contrôleurs ni des protections des modèles.
- Aucune migration créée ; les migrations existantes ont été exécutées **uniquement** sur la base de test isolée.
- `.env` inchangé ; production jamais utilisée ; aucune donnée artificielle dans une base réelle.
- Aucune correction ni aucun réalignement.
- Aucun commit, aucun push, aucun déploiement.
- Instance MySQL 8 jetable arrêtée en fin d'intervention.

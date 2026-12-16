# GESTOK : lot H2a, commande de diagnostic de cohérence du stock

| | |
|---|---|
| **Date** | 16-12-2026 |
| **Branche** | `feature/etats-stock-cmup` (base `6433588`), modifications **non commitées** |
| **Autorisation** | H2a uniquement (rapport H2 validé ; P-D1 à P-D8 arbitrées) |
| **Commande** | `php artisan gestok:stock:diagnostic-coherence` |

---

## 1. Synthèse

- **Fonction** : la commande mesure, pour chaque article :
  - l'écart entre le stock disponible (projection) et le registre (stock initial + mouvements, ajustements signés compris) ;
  - les stocks négatifs (projection, registre, stock initial, registre devenu négatif à un moment) ;
  - les mouvements sans date et les mouvements futurs ;
  - les ajustements, y compris les anciens sans sens.
- **Restitution** : une synthèse en console, la liste des articles en anomalie, un export CSV par article et un export CSV des mouvements signalés.
- **Lecture seule stricte** :
  - aucune requête d'écriture ;
  - hors tests, lecture dans une transaction MySQL/MariaDB déclarée `READ ONLY`, annulée à la fin ;
  - le compte SQL est contrôlé : avertissement s'il dispose de droits d'écriture, et refus avec `--exiger-lecture-seule`.
  - Aucune correction, aucun réalignement.
- **Tests** : 7 tests dédiés (78 assertions), réussis sur **MariaDB 10.11** et sur **MySQL 8.0.33**. Suite complète sur MariaDB : **1 079 réussis sur 1 081**, avec les 2 échecs historiques.
- **Démonstration sur MySQL 8** avec un vrai compte limité à `SELECT` (voir § 5).

---

## 2. Fichiers créés ou modifiés

| Fichier | Statut |
|---|---|
| `app/Console/Commands/DiagnosticCoherenceStock.php` | **Créé** : la commande |
| `tests/Feature/Stock/DiagnosticCoherenceStockTest.php` | **Créé** : 6 tests (jeu connu, synthèse, aucune écriture, options, protections, base vide) |
| `tests/Feature/Stock/DiagnosticCoherenceLectureSeuleTest.php` | **Créé** : 1 test (transaction `READ ONLY` hors tests transactionnels) |
| `tests/Feature/Inventaire/InventaireCorrectionsFinalesTest.php` | **Modifié (test seulement)** : une comparaison de valeurs JSON rendue indépendante de l'ordre des clés (§ 4.3) |
| `docs/PROCEDURE_MISE_A_JOUR_GESTOK.md` | **Modifié** : commande ajoutée aux contrôles de données en lecture seule (§ 7) |
| `docs/RAPPORT_H2A_DIAGNOSTIC_COHERENCE.md` | **Créé** : ce rapport (documentation de la commande) |

**Aucune migration**, aucun fichier de configuration modifié, aucun code métier modifié.

---

## 3. Documentation de la commande

### 3.1 Règles de calcul

| Grandeur | Définition |
|---|---|
| `stock_registre` | Stock initial + variation signée de **tous** les mouvements : `ENTREE` +, `SORTIE` et `REBUT` −, `AJUSTEMENT` + ou − selon `sens`, ancien `AJUSTEMENT` sans sens = 0. Règle unique : `MouvementStock::variation()`, la même que la valorisation, les états et le module Inventaires |
| `ecart` | `stock_disponible` − `stock_registre` |
| `stock_registre_etats` | Stock initial + mouvements **datés jusqu'à la date de référence**, comme les états |
| `registre_minimum`, `date_premier_registre_negatif` | Registre cumulé dans l'ordre de la valorisation (date, puis identifiant). « ouverture » si le stock initial est déjà négatif |
| Mouvement futur | Daté après la date de référence (aujourd'hui, par défaut, dans le fuseau `Africa/Ouagadougou`) |

Le calcul est fait en PHP, par une seule lecture ordonnée des mouvements (curseur), **sans fonction de fenêtre** : il est compatible avec MySQL 5.7, MySQL 8 et MariaDB.

### 3.2 Codes d'anomalie (colonne `anomalies`, séparés par `|`)

| Code | Signification |
|---|---|
| `ECART` | Stock disponible différent du registre |
| `PROJECTION_NEGATIVE` | Stock disponible négatif |
| `REGISTRE_NEGATIF` | Registre négatif |
| `STOCK_INITIAL_NEGATIF` | Stock initial négatif |
| `REGISTRE_NEGATIF_DANS_LE_TEMPS` | Registre devenu négatif à un moment (ou dès l'ouverture) |
| `MOUVEMENT_SANS_DATE` | Au moins un mouvement sans date (ignoré par les états) |
| `MOUVEMENT_FUTUR` | Au moins un mouvement daté après la date de référence |
| `AJUSTEMENT_SANS_SENS` | Au moins un ancien ajustement sans sens (ignoré) |

### 3.3 Paramètres

| Option | Effet |
|---|---|
| `--csv=FICHIER` | Détail par article (une ligne par article ; colonnes au § 3.4) |
| `--mouvements-csv=FICHIER` | Liste des mouvements sans date ou futurs : identifiant, article, type, sens, quantité, dates, origine, anomalie |
| `--date=AAAA-MM-JJ` | Date de référence (défaut : aujourd'hui) |
| `--article=ID` (répétable) | Limite le diagnostic à ces articles |
| `--anomalies-seulement` | N'exporte et n'affiche que les articles en anomalie |
| `--limite=N` | Nombre d'articles affichés dans la console (défaut : 30 ; le CSV contient tout) |
| `--ecraser` | Autorise le remplacement d'un fichier CSV existant (refusé par défaut) |
| `--exiger-lecture-seule` | Refuse de s'exécuter si le compte SQL dispose de droits d'écriture (recommandé, P-D1) |

**Format CSV** : UTF-8 avec BOM (ouverture directe dans Excel), séparateur `;`, articles triés par écart décroissant en valeur absolue.

### 3.4 Colonnes du CSV par article

`article_id`, `code`, `libelle`, `categorie`, `archive`, `stock_initial`, `stock_disponible`, `stock_registre`, `ecart`, `stock_registre_etats`, `nb_mouvements`, `mouvements_sans_date`, `variation_sans_date`, `mouvements_futurs`, `variation_futurs`, `ajustements_plus`, `quantite_ajustements_plus`, `ajustements_moins`, `quantite_ajustements_moins`, `ajustements_sans_sens`, `registre_minimum`, `date_premier_registre_negatif`, `dernier_mouvement`, `anomalies`.

### 3.5 Exemples

```bash
php artisan gestok:stock:diagnostic-coherence
```

```bash
php artisan gestok:stock:diagnostic-coherence --csv=diagnostic_coherence.csv --mouvements-csv=mouvements_signales.csv
```

```bash
php artisan gestok:stock:diagnostic-coherence --anomalies-seulement --csv=anomalies.csv --limite=100
```

```bash
php artisan gestok:stock:diagnostic-coherence --article=12 --article=57
```

```bash
php artisan gestok:stock:diagnostic-coherence --date=2026-12-31 --csv=fin_annee.csv
```

---

## 4. Tests

### 4.1 Jeu de données connu (9 articles, résultats attendus vérifiés colonne par colonne)

| Article | Situation | Résultat attendu (vérifié) |
|---|---|---|
| Cohérent | 10 + 5 − 2 = 13 = disponible | Écart 0, aucune anomalie |
| Paramétrage écrasé | Disponible 14, aucun mouvement | Écart +4, `ECART` |
| Initial négatif | −4 + 10 = 6 = disponible | `STOCK_INITIAL_NEGATIF`, registre négatif « ouverture » |
| Registre négatif | 0 + 2 − 5 = −3 ; disponible 0 | Écart +3 ; négatif depuis J−4 |
| Disponible négatif | Disponible −2, registre 0 | `ECART`, `PROJECTION_NEGATIVE` |
| Ajustements | 10 + 3 − 2 = 11 | 1 ajustement + (3), 1 ajustement − (2), écart 0 |
| Sans date | Entrée de 3 sans date | Registre 8, registre des états 5, `MOUVEMENT_SANS_DATE` |
| Futur | Entrée de 4 à J+10 | Registre 9, registre des états 5, `MOUVEMENT_FUTUR` |
| Sans sens | Ancien ajustement de 7 | Ignoré (registre 5), `AJUSTEMENT_SANS_SENS` |

### 4.2 Tests et résultats

| Test | Vérifie | MariaDB 10.11 | MySQL 8.0.33 |
|---|---|---|---|
| `test_calculs_sur_un_jeu_connu_et_export_csv` | Calculs ; ajustements + et − ; articles sans mouvement ; stocks négatifs ; CSV (BOM, colonnes, tri) ; registre identique à celui de `LectureStock` (module Inventaires) | ✓ | ✓ |
| `test_synthese_dans_la_console` | Les 16 indicateurs de la synthèse | ✓ | ✓ |
| `test_aucune_donnee_modifiee_et_aucune_requete_d_ecriture` | Instantané des tables identique avant et après ; aucune requête `INSERT`, `UPDATE`, `DELETE`, `ALTER`, `CREATE`, `DROP`, `TRUNCATE`, `REPLACE` | ✓ | ✓ |
| `test_options_filtre_anomalies_date_et_mouvements` | `--anomalies-seulement`, `--article`, `--date`, `--mouvements-csv` | ✓ | ✓ |
| `test_fichier_existant_protege_et_compte_avec_droits_d_ecriture` | Fichier existant protégé (`--ecraser`) ; avertissement sur un compte avec droits d'écriture ; refus avec `--exiger-lecture-seule` | ✓ | ✓ |
| `test_base_sans_article` | Base vide : « Aucune anomalie détectée. » | ✓ | ✓ |
| `test_transaction_en_lecture_seule_hors_tests_transactionnels` | Hors transaction : `SET TRANSACTION READ ONLY`, puis annulation ; aucune donnée modifiée | ✓ | ✓ |

**Résultats globaux :**
- MariaDB (base de test `gestok_test`) : 7/7 ; suite complète **1 079/1 081** (8 737 assertions), avec les 2 échecs historiques `AuthenticationTest::test_users_can_logout` et `ExampleTest`.
- MySQL 8.0.33 (instance jetable, voir ci-dessous) : tests H2a **et** module Inventaires, **92/92** (830 assertions). Le correctif 3065 et toutes les règles du module sont donc aussi vérifiés sur MySQL réel.

**Instance MySQL jetable :**
- MySQL 8.0.33 (paquet conda-forge), installé sans privilèges dans le dossier temporaire de la session ;
- port 3308, base `gestok_h2a_test` ;
- arrêtée après usage ;
- aucune base existante touchée.

### 4.3 Ajustement d'un test du module Inventaires

Sur MySQL réel, un test du module échouait : `test_c_a_recomptage_qui_change_l_ecart_efface_le_motif_et_le_journalise`.
- **Cause** : MySQL réordonne les clés des colonnes JSON (`valeur_avant`), et le test comparait l'ordre des clés avec `assertSame`. Ce n'est **pas une anomalie du code** : les valeurs enregistrées sont exactes.
- **Correction** : comparaison avec `assertEquals`, indépendante de l'ordre des clés. Aucun autre test n'est concerné.

---

## 5. Exécution sur une copie récente de production (P-D1)

> **Ne pas exécuter sur la production.** Utiliser une copie récente, restaurée sur un serveur distinct, avec un compte limité à `SELECT`.

**1. Créer le compte en lecture seule** sur le serveur de la copie, par l'administrateur de la base. Le mot de passe est à choisir et à ne jamais diffuser :

```sql
CREATE USER 'gestok_lecture'@'localhost' IDENTIFIED BY '<mot de passe à définir>';
GRANT SELECT, SHOW VIEW ON <base_copie>.* TO 'gestok_lecture'@'localhost';
```

**2. Lancer la commande** depuis le répertoire de l'application, en désignant la copie et le compte par des variables d'environnement. Le fichier `.env` n'est pas modifié : les variables passées sur la ligne de commande priment. Ne pas laisser le mot de passe dans l'historique du terminal (le saisir dans une variable lue au clavier, par exemple).

```bash
read -s -p "Mot de passe du compte gestok_lecture : " MDP; echo
```

```bash
DB_HOST=<serveur_copie> DB_DATABASE=<base_copie> DB_USERNAME=gestok_lecture DB_PASSWORD="$MDP" php artisan gestok:stock:diagnostic-coherence --exiger-lecture-seule --csv=diagnostic_coherence.csv --mouvements-csv=mouvements_signales.csv
```

**3. Contrôler l'en-tête de la sortie** : la ligne « Base : … ; compte : … » doit désigner la copie et le compte `gestok_lecture`. Avec `--exiger-lecture-seule`, la commande refuse de s'exécuter si le compte peut écrire.

**4. Transmettre** les deux fichiers CSV et la synthèse affichée. Ils servent à arbitrer H2b à H2f et l'inventaire de reprise. Les fichiers contiennent des codes et libellés d'articles, mais aucune donnée personnelle.

**Démonstration réalisée sur MySQL 8 (instance jetable)** avec un compte `lecteur` limité à `SELECT` et trois articles fictifs :
- aucun avertissement de droits d'écriture ;
- `--exiger-lecture-seule` accepté ;
- deux articles en anomalie détectés : registre −4 avec écart +4 ; écart +1 avec un mouvement futur ;
- CSV produit ;
- **sommes de contrôle des tables identiques avant et après**.

Requêtes SQL complémentaires, en lecture seule : annexe A de `docs/RAPPORT_H2_DIAGNOSTIC_REGISTRE_STOCK.md`.

---

## 6. Limites

- La commande lit le stock tel qu'il est enregistré. Elle **n'explique pas** l'origine d'un écart ; l'historique Git (rapport H1, § 5.2) et les requêtes de l'annexe A de H2 y aident.
- **Volume** : une lecture séquentielle de tous les mouvements (curseur) et un tableau en mémoire par article. C'est adapté à des dizaines de milliers de mouvements ; un volume très supérieur se traite par `--article`.
- **Articles orphelins** : un mouvement dont l'article n'existe plus est ignoré (il ne peut pas exister tant que la cascade de suppression est en place ; voir P-D8).

---

## 7. Contraintes respectées

- H2b, H2c, H2d, H2e et H2f non commencés.
- Aucune migration, aucune donnée modifiée, aucun déploiement.
- Commande **non exécutée sur la production**.
- Aucun commit, aucun push.

# GESTOK : H2c-0, tests de référence avant la centralisation du stock

| | |
|---|---|
| **Date** | 16-12-2026 |
| **Branche** | `feature/etats-stock-cmup` |
| **Commit de référence** | `97d33fa2218f6ba777548f7ac1a9e21fc13ae49c` (H2b), identique à `origin/feature/etats-stock-cmup` |
| **Périmètre** | Analyse des tests existants des 7 chemins d'écriture du stock, ajout des seuls tests manquants, exécution, rapport. **Aucun code applicatif modifié**, aucune migration, aucune donnée réelle, aucun commit. H2c-1 non commencé. |
| **Bases utilisées** | `gestok_test` (MariaDB 10.11.14, imposée par `phpunit.xml`) ; instance MySQL 8.0.33 jetable (dossier temporaire de session, port 3308), démarrée pour les seuls tests sensibles au moteur, puis arrêtée. |

---

## 1. État initial du dépôt

- `git status` propre au démarrage ; HEAD `97d33fa`, sans écart avec GitHub.
- Depuis `97d33fa`, **aucun fichier applicatif n'a changé** : les seuls ajouts de H2c-0 sont 2 fichiers de tests et le présent rapport.

## 2. Résultats antérieurs réutilisés

Les résultats ci-dessous ont été obtenus **avant** H2c-0, sur un code applicatif identique à `97d33fa`. Ils restent valables, car aucun fichier applicatif n'a été modifié depuis. **Ils n'ont pas été réexécutés en H2c-0**, sauf mention contraire au § 5.

| Campagne | Base | Résultat | Origine |
|---|---|---|---|
| Suites liées au stock : `L14`, `Finalisation`, `Stock`, `Inventaire`, `Etats` | MariaDB | 423 / 423 (3 601 assertions) | Audit préalable à H2c, sur `97d33fa` |
| Stock, États, Inventaire, Articles (lot E), Évolution, Consultant | MariaDB | 310 / 310 | Rapport H2b (§ 5.2) |
| Suite complète | MariaDB | 1 091 / 1 093 ; 2 échecs historiques Breeze (`AuthenticationTest::test_users_can_logout`, `ExampleTest`) | Rapport H2b (§ 5.2) |
| Tests liés à H2b | MySQL 8.0.33 | 73 / 73 | Rapport H2b (§ 5.2) |
| Socle des droits : Consultant, Sécurité, `InventaireSecuriteTest` | MariaDB | 349 / 349 | Audit préalable du rôle Auditeur, sur `97d33fa` |

## 3. Matrice de couverture des sept chemins d'écriture

**Légende :**
- **C** : couvert par des tests existants vérifiés ;
- **P** : partiellement couvert ;
- **A** : absent avant H2c-0 ;
- **+** : comblé par un test H2c-0 (§ 4).

### 3.1 Tests existants par chemin (86 tests identifiés et réutilisés)

| # | Chemin | Tests existants (fichier : tests) | Comportements effectivement vérifiés |
|---|---|---|---|
| 1 | **Création d'un article** (3) | `Stock/ParametrageStockH2bTest` : `test_1`, `test_2`, `test_9` | Création à 0 / 0 ; stock disponible frauduleux refusé (valeur, négatif, non entier) ; aucun mouvement |
| 2 | **Paramétrage du stock initial** (14) | `ParametrageStockH2bTest` : `test_3` à `test_8`, `test_10`, fenêtre, droits (9) ; `Etats/CoutStockInitialTest` : refus du paramétrage tardif, coût figé et prix actuel (2) ; `Etats/CorrectionsAuditGlobalTest` : saisie négative refusée (1) ; `Evolution/AnomaliesFinalesTest` : `a_1_a_5` (1) ; `Consultant/A2A3EtatsMouvementsTest` : `test_consultant_aucune_operation_de_stock` (1) | Stock disponible jamais pris dans la requête ; stock initial seulement sans mouvement ni écart (projection suivante) ; aucun réalignement ; prix et seuil modifiables ; transaction et verrou (non éprouvés en concurrence) ; Consultant 403 |
| 3 | **Réception d'une commande** (13) | `Finalisation/CommandesTest` : atomicité sur ligne invalide, rejeu, réservation (3) ; `Consolidation/DoubleComptageStockTest` : 5 tests dont l'**interruption au 2e mouvement** (5) ; `Finalisation/ReceptionCommandeConcurrenceTest` (multiprocessus) (2) ; `Inventaire/InventaireNonRegressionTest` : réception multiligne et verrouillage ordonné (1) ; `Consultant/A1CommandesTest::test_seul_le_gestionnaire_receptionne` (1) ; `Inventaire/InventaireComptageTest::test_aucun_mouvement_antidate_avant_le_comptage` (1) | Stock +q et une `ENTREE` par ligne ; stock initial jamais modifié (P1-04) ; jeton anti-rejeu ; reste à recevoir ; annulation totale en cas de panne ; concurrence réelle ; Gestionnaire seul ; plancher du comptage |
| 4 | **Livraison d'une demande** (24) | `L14/LivraisonDemandeTest` (19), dont les erreurs applicatives et SQL **à la 2e sortie et pendant le décrément** ; `L14/LivraisonConcurrenceTest` (multiprocessus, dont processus tué) (4) ; `Evolution/CorrectifsFinauxTest::test_d2_10_11_15…` (1) | Quantités accordées, lignes nulles, quantités négatives, besoin total par article, refus global, anti-rejeu, origine et référence, annulation totale, concurrence réelle, interruption |
| 5 | **Mise au rebut** (5) | `InventaireNonRegressionTest::test_mise_au_rebut_inchangee_et_desormais_atomique` ; `LotsAD/LotBClassementPerformancesTest::test_b2_…` ; `Consultant/ComptesRolesRegularisationTest::test_compte_sans_role_…` ; `Inventaire/InventaireFuseauHoraireTest::test_dates_du_module_suivent_le_fuseau_du_site` ; `CorrectifsFinauxTest::test_d2_16_…` | Stock −q, `REBUT` avec origine, « Stock insuffisant », 404, 403 ; plancher et fuseau. **Atomicité non éprouvée** (malgré le nom du premier test) ; **pas de test de concurrence** |
| 6 | **Validation d'un inventaire** (24) | `Inventaire/InventaireValidationTest` (17) ; `Inventaire/InventaireCorrectionsFinalesTest` : `c_a_validation_refusee…`, `c_c_aucun_participant…`, trois `c_d_…` (5) ; `InventaireSecuriteTest::test_role_et_permission_exiges` (1) ; `InventaireCircuitTest::test_inventaire_valide_definitif` (1) | Ajustements signés, écart nul, atomicité (ligne bloquante, **erreur en cours d'écriture**), double validation, non-auto-validation, mouvements après comptage, divergence conservée, réalignement explicite et tracé, CMUP sur manque et surplus. **Pas de concurrence réelle** avec une autre opération |
| 7 | **Régularisation d'un stock initial négatif** (3) | `CorrectionsAuditGlobalTest` : `test_regularisation_tracee_ecran_et_commande_sans_valeur_inventee`, `test_stock_initial_negatif_existant_sans_plantage_et_signale`, `test_fiche_article_signale_le_stock_initial_negatif` | Droits (403), motif, valeur négative refusée, commande (simulation, refus, enregistrement), journal en ajout seul, aucun mouvement, coût non inventé. **Stock disponible après régularisation non vérifié** ; **succès par l'écran non vérifié** ; atomicité et concurrence absentes |

### 3.2 Couverture par invariant (avant, puis après H2c-0)

| Invariant | 1 Création | 2 Paramétrage | 3 Réception | 4 Livraison | 5 Rebut | 6 Inventaire | 7 Régularisation |
|---|---|---|---|---|---|---|---|
| Variation du stock disponible conforme | C | C | C | C | C | C | **A → +** (projection inchangée) |
| Mouvement correctement enregistré | C | C (aucun) | C | C | C | C | C (aucun) |
| Quantités et coûts cohérents ; CMUP | — | C (coût) | **P → +** (prix et CMUP après une réception HTTP) | C | C | C | C (coût non inventé) |
| Mouvements historiques intacts | **A → +** | **A → +** | **A → +** | **A → +** | **A → +** | **A → +** | **A → +** |
| Écart historique conservé (Δ projection = Δ registre) | C | C | **A → +** | **A → +** | **A → +** | C | C (exception P-D5) |
| Annulation totale en cas d'erreur | — (une écriture) | — (une écriture) | C | C | **A → +** | C | **A → +** |
| Concurrence réelle | — | **A → +** | C | C | **A → +** | **A → +** | **A → +** |
| Droits | C | C | C | C | C | C | C |

## 4. Tests complémentaires ajoutés et justification

**2 fichiers nouveaux. Aucun test existant modifié.**

### 4.1 `tests/Feature/Stock/H2c0ReferenceEcrituresTest.php` (`RefreshDatabase`)

| Test | Lacune comblée |
|---|---|
| `test_reception_sur_article_en_ecart_meme_variation_prix_et_cmup` | Δ = +4 des deux côtés sur un article en écart ; `ENTREE` (quantité, prix 130, origine, auteur) ; stock initial intact ; **CMUP après une réception réelle** : (8 × 100 + 4 × 130) / 12 = 110 |
| `test_livraison_sur_article_en_ecart_meme_variation` | Δ = −5 des deux côtés, écart −1 conservé. Fige la règle actuelle : la disponibilité est contrôlée sur la projection, et non sur le registre. |
| `test_mise_au_rebut_sur_article_en_ecart_meme_variation` | Δ = −4 des deux côtés, écart conservé |
| `test_regularisation_par_l_ecran_ne_modifie_pas_le_stock_disponible` | Succès par l'écran : stock initial −5 → 3, **stock disponible inchangé** (P-D5), journal d'origine `ecran`, aucun mouvement |
| `test_aucune_operation_ne_modifie_ni_ne_supprime_un_mouvement_existant` | Les 7 chemins exécutés à la suite (réussis ou refusés) : les 3 mouvements antérieurs restent identiques colonne par colonne ; exactement 5 mouvements ajoutés ; écarts historiques (+3, −2) conservés |
| `test_mise_au_rebut_echec_a_l_ecriture_du_mouvement_rien_n_est_ecrit` | Panne simulée à l'écriture du mouvement : décrément annulé |
| `test_regularisation_echec_a_l_ecriture_du_stock_initial_journal_annule` | Panne simulée à l'écriture du stock initial : journal annulé |
| `test_cible_h2c4_livraison_refusee_si_un_article_a_disparu` | **Ignoré** (`markTestSkipped`) : comportement **cible** de H2c-4, prêt à être activé (§ 7.1) |

### 4.2 `tests/Feature/Stock/H2c0ConcurrenceTest.php` (`DatabaseMigrations`, seconde connexion dans un processus PHP séparé, vraies routes)

Schéma commun :
- la livraison s'exécute dans une transaction ouverte, qui garde le verrou de l'article ;
- la seconde opération démarre dans l'autre processus, et le test vérifie qu'elle **attend** ;
- la livraison est validée, puis la seconde opération relit l'état réel.

Ce procédé est réutilisé de `RequeteDansUnAutreProcessus`, comme dans `ReceptionCommandeConcurrenceTest`.

| Test | Lacune comblée |
|---|---|
| `test_parametrage_pendant_une_livraison_aucune_mise_a_jour_perdue` | Le paramétrage (nouveau prix) attend la livraison. Stock final 6 : la sortie n'est pas écrasée. |
| `test_parametrage_du_stock_initial_pendant_une_livraison_refuse_apres_relecture` | Écran ouvert avant la livraison, puis stock initial modifié : refus (« mouvements de stock ») après relecture ; aucun paramétrage tardif |
| `test_mise_au_rebut_pendant_une_livraison_jamais_de_stock_negatif` | Rebut de 3 sur 5 pendant une livraison de 4 : « Stock insuffisant », stock 1, aucun `REBUT` |
| `test_validation_d_inventaire_pendant_une_livraison_jamais_d_ecriture_incorrecte` | Aucune écriture incorrecte ; résultat final exact (registre = stock disponible = 5, un ajustement −2). Révèle un **faux refus** (§ 7.2). |
| `test_cible_h2c5_validation_d_inventaire_simultanee_reussit_sans_relance` | **Ignoré** : comportement **cible** de H2c-5 |
| `test_deux_regularisations_simultanees_du_meme_stock_initial_negatif` | La seconde attend, puis est refusée (« n'est pas négatif ») ; un seul journal ; projection inchangée |

**Total : 14 méthodes, soit 12 tests actifs et 2 tests cibles ignorés.**

**Non ajoutés, car déjà couverts :**
- atomicité de la réception, de la livraison et de la validation ;
- concurrence réception-réception et livraison-livraison ;
- création d'article (H2b) ;
- paramétrage (H2b), y compris sa règle d'écart ;
- droits de réception et Consultant.

**Non ajoutés, car sans objet :** atomicité de la création et du paramétrage (une seule écriture SQL).

## 5. Résultats des tests réellement exécutés en H2c-0

| N° | Commande | Base | Résultat |
|---|---|---|---|
| 1 | `php artisan test tests/Feature/Stock/H2c0ReferenceEcrituresTest.php` | MariaDB | 7 réussis, 1 ignoré (44 assertions) |
| 2 | `php artisan test tests/Feature/Stock/H2c0ConcurrenceTest.php` (**première version**) | MariaDB | 4 réussis, **1 échec** : `test_validation_d_inventaire_pendant_une_livraison_…` (faux refus de validation, analysé au § 7.2 ; le test a ensuite été réécrit pour exiger l'absence d'écriture incorrecte, et un test cible ignoré a été ajouté) |
| 3 | Les deux fichiers ensemble (version finale) | MariaDB | **12 réussis, 2 ignorés** (80 assertions) |
| 4 | `H2c0ConcurrenceTest` rejoué 2 fois (stabilité) | MariaDB | 5 réussis, 1 ignoré, à chaque passage |
| 5 | `phpunit -c …/phpunit-mysql8.xml tests/Feature/Stock/H2c0ReferenceEcrituresTest.php` | MySQL 8.0.33 | 7 réussis, 1 ignoré (44 assertions) |
| 6 | `phpunit -c …/phpunit-mysql8.xml tests/Feature/Stock/H2c0ConcurrenceTest.php` | MySQL 8.0.33 | 5 réussis, 1 ignoré (36 assertions) |
| 7 | `phpunit -c …/phpunit-mysql8.xml tests/Feature/L14/LivraisonConcurrenceTest.php` (existant, **jamais exécuté sur MySQL 8 auparavant**) | MySQL 8.0.33 | 4 / 4 (26 assertions) |
| 8 | `phpunit -c …/phpunit-mysql8.xml tests/Feature/Finalisation/ReceptionCommandeConcurrenceTest.php` (existant, idem) | MySQL 8.0.33 | 2 / 2 (15 assertions) |
| 9 | `php artisan test tests/Feature/Stock tests/Feature/Inventaire` (non-régression des dossiers touchés) | MariaDB | **116 réussis, 2 ignorés** (1 045 assertions), 0 échec |
| 10 | `git add -N` puis `git diff --check` puis `git reset` | — | Aucun défaut d'espacement |

**Explorations hors dépôt** (fichiers dans le dossier temporaire de session, **non ajoutés à la suite**), pour documenter le comportement actuel :

| Exploration | Base | Constat |
|---|---|---|
| Article disparu lors d'une livraison | MariaDB | § 7.1 |
| Livraison réelle après comptage, puis validation séquentielle | MariaDB | Validation réussie (aucun faux refus en séquentiel) |
| Validation concurrente d'une livraison, avec le détail du refus | MariaDB et MySQL 8 | § 7.2 (même comportement sur les deux moteurs) |

**Non réexécutée :** la suite complète. Aucun fichier applicatif n'a changé, les nouveaux tests sont isolés et les dossiers voisins ont été rejoués (commande 9). Le résultat de référence reste 1 091 / 1 093 (§ 2).

**Limites de l'environnement :**
- MySQL 8.0.33 est une instance locale jetable (conda-forge), et non un serveur de production ;
- MariaDB 10.11.14 a dû être redémarrée une fois au cours de la session précédente (service arrêté) ;
- les tests de concurrence reposent sur des délais (`usleep`) pour mettre la seconde requête en attente ; ils ont été rejoués pour en vérifier la stabilité.

## 6. Couverture des transactions, de la concurrence et des règles métier

| Domaine | État après H2c-0 |
|---|---|
| **Atomicité** | Les 7 chemins sont couverts. Les opérations à plusieurs écritures (réception, livraison, rebut, inventaire, régularisation) sont annulées entièrement sur une panne simulée en cours d'écriture ; création et paramétrage tiennent en une écriture. |
| **Concurrence réelle** | Réception-réception, livraison-livraison (existants, désormais aussi validés sur MySQL 8) ; paramétrage, rebut, validation d'inventaire et double régularisation face à une opération concurrente (nouveaux, MariaDB et MySQL 8) |
| **Pertes de mise à jour** | Aucune constatée : paramétrage et rebut attendent le verrou et relisent l'état réel |
| **Gestionnaire seul en réception** | `A1CommandesTest`, `CommandesTest`, `ReceptionCommandeConcurrenceTest` |
| **Consultant en consultation seule** | `A2A3EtatsMouvementsTest`, `InventaireNonRegressionTest` (rebut 403), `ConsultantSocleTest` |
| **Validation et livraison inchangées** | `L14/*`, `Finalisation/*`, `Securite/CircuitDemandesTest` |
| **Quantités accordées jamais réinitialisées après un rejet** | `Evolution/Lot2HistoriqueRejetsTest::test_26_27_28_…`, `CorrectifsFinauxTest::test_d4_25_a_32_…`, `Consolidation/QuantitesAccordeesSansAccordTest` ; aucune remise à zéro dans `app/` (vérifié) |
| **Écarts historiques non corrigés automatiquement** | `InventaireValidationTest::test_divergence_historique_conservee_sans_regularisation` + nouveaux tests (réception, livraison, rebut, enchaînement des 7 chemins) |
| **Paramétrage initial** | H2b (stock disponible jamais pris dans la requête, paramétrage tardif interdit) + nouveau test de concurrence ; régularisation sans modification du stock disponible (nouveau) |

## 7. Lacunes et risques résiduels

### 7.1 Article disparu lors d'une livraison (comportement actuel constaté)

Exploration : ligne orpheline obtenue en supprimant l'article par SQL, contraintes désactivées. C'est le seul moyen, car `article_demandes.article_id` est en `ON DELETE CASCADE` et l'application ne supprime jamais physiquement un article.

**Résultat :**
- message « Demande livrée » ;
- statut « En attente réception demandeur », `livraison = 1` ;
- **une seule sortie**, celle de l'article présent ;
- **le journal de livraison indique `quantite_livree: 3` pour l'article disparu**, alors qu'aucune sortie n'existe.

Le défaut est donc **double** : la ligne est ignorée en silence, **et le journal est inexact**.

- Le comportement cible (refus explicite, aucune écriture, statut inchangé) est décrit par `test_cible_h2c4_livraison_refusee_si_un_article_a_disparu`, ignoré jusqu'à H2c-4.
- Le message exact restera à fixer en H2c-4.
- Le cas est **peu probable en exploitation** : il faut une suppression SQL hors application.

### 7.2 Faux refus d'une validation d'inventaire concurrente (défaut révélé par H2c-0)

**Constat** (MariaDB 10.11 et MySQL 8.0.33, isolation `REPEATABLE-READ`) : une validation démarrée pendant une livraison du même article est refusée avec « Le stock disponible a été modifié hors mouvement depuis le comptage : nouveau comptage requis ».

**Cause :**
- avant d'attendre le verrou des articles, `GestionInventaires::valider` exécute une lecture non verrouillante (`refuserAutoDecision` → `Perimetre::aParticipe`), qui fige l'image de lecture de la transaction ;
- après le verrou, la projection est lue à jour (lecture verrouillante), mais le registre (`LectureStock`, lecture ordinaire) est calculé sur l'image figée, sans la sortie ;
- le contrôle voit alors une projection modifiée sans mouvement correspondant.

**Gravité : faible.** Le refus est **sûr** : aucune écriture, inventaire toujours « à valider », et une nouvelle tentative réussit avec le bon résultat (5 / 5). Il n'y a ni perte ni écriture erronée.

**Prise en compte :**
- `test_validation_d_inventaire_pendant_une_livraison_jamais_d_ecriture_incorrecte` exige l'absence d'écriture incorrecte et l'exactitude après relance ;
- `test_cible_h2c5_…` (ignoré) décrit la cible.

**Conséquence pour H2c :** `RegistreStock` devra lire le registre **après** le verrouillage, par des lectures à jour (par exemple les mouvements de l'article lus sous verrou), et ne jamais s'appuyer sur une image de lecture antérieure. La même précaution vaut pour tout contrôle « existe-t-il un mouvement ? ». Le paramétrage H2b fonctionne aujourd'hui (test de concurrence réussi), mais seulement parce que sa transaction commence par le verrou : c'est fragile.

### 7.3 Autres risques résiduels

| Risque | Statut |
|---|---|
| Réception en 1 seule tentative (DC-2) | Inchangé ; non éprouvé par un interblocage réel (difficile à provoquer de façon déterministe) |
| Concurrence réception-livraison sur un même article | Non testée spécifiquement : l'incrément et le décrément conditionnel sont atomiques en SQL et verrouillés ; risque jugé faible |
| Concurrence réception-validation et rebut-validation d'inventaire | Même mécanisme que livraison-validation (§ 7.2) ; non dupliquée |
| Tests qui écrivent directement en base (outils de test) | Sans effet en H2c ; à traiter en H2d (gardes) |
| Délais dans les tests de concurrence | Stables sur 3 passages ; dépendance au temps documentée |

## 8. Recommandation sur le passage à H2c-1

La référence est **suffisamment solide** pour autoriser H2c-1 (création de `RegistreStock` sans appelant) :
- les 7 chemins sont couverts sur l'écriture du stock, le mouvement, l'atomicité, l'écart historique, l'intégrité des mouvements antérieurs, les droits et la concurrence réelle ;
- les comportements critiques sont validés sur MariaDB **et** MySQL 8 ;
- deux comportements cibles sont prêts à être activés (H2c-4 et H2c-5).

**Conditions recommandées pour H2c-1 et les étapes suivantes :**
1. **Tests bloquants** à chaque sous-étape :
   - les 12 tests H2c-0 ;
   - les 86 tests existants de la matrice ;
   - les dossiers Stock, Inventaire, L14 et Finalisation ;
   - la suite complète (1 091 / 1 093) à la clôture.
2. **Lecture du registre sous verrou** inscrite dans la conception de `RegistreStock` (§ 7.2).
3. **H2c-4** : activer `test_cible_h2c4_…`, fixer le message et corriger aussi le journal de livraison (§ 7.1).
4. **H2c-5** : activer `test_cible_h2c5_…`.

---

### Clôture

| Élément | Détail |
|---|---|
| **Fichiers consultés** | Tests : `tests/Support/RequeteDansUnAutreProcessus.php` ; `tests/Feature/L14/LivraisonDemandeTest.php`, `LivraisonConcurrenceTest.php` ; `tests/Feature/Finalisation/CommandesTest.php`, `ReceptionCommandeConcurrenceTest.php` ; `tests/Feature/Consolidation/DoubleComptageStockTest.php` ; `tests/Feature/Evolution/CorrectifsFinauxTest.php`, `Lot2HistoriqueRejetsTest.php` ; `tests/Feature/Inventaire/OutilsInventaire.php`, `InventaireNonRegressionTest.php`, `InventaireValidationTest.php`, `InventaireCorrectionsFinalesTest.php`, `InventaireCircuitTest.php`, `InventaireComptageTest.php`, `InventaireSecuriteTest.php`, `InventaireFuseauHoraireTest.php` ; `tests/Feature/Etats/CorrectionsAuditGlobalTest.php`, `CoutStockInitialTest.php` ; `tests/Feature/Consultant/A1CommandesTest.php`, `A2A3EtatsMouvementsTest.php`, `ComptesRolesRegularisationTest.php` ; `tests/Feature/LotsAD/LotBClassementPerformancesTest.php` ; `tests/Feature/Stock/ParametrageStockH2bTest.php`. Code (lecture) : `app/Http/Controllers/CoutStockInitialController.php`, `InventaireController.php`, `app/Inventaires/LectureStock.php`, `app/Etats/Valorisation.php`, `database/migrations/2026_04_14_173541_create_article_demande_table.php`. |
| **Fichiers créés** | `tests/Feature/Stock/H2c0ReferenceEcrituresTest.php`, `tests/Feature/Stock/H2c0ConcurrenceTest.php`, `docs/RAPPORT_H2C_0_TESTS_REFERENCE.md` |
| **Fichiers modifiés** | Aucun |
| **Tests existants réutilisés** | 86 (matrice § 3.1) ; 6 d'entre eux réexécutés sur MySQL 8 (commandes 7 et 8), ainsi que les dossiers Stock et Inventaire sur MariaDB (commande 9) |
| **Tests complémentaires ajoutés** | 14 méthodes : 12 actives et 2 cibles ignorées |
| **Échecs** | Un seul, sur la première version d'un test nouveau (commande 2) : il a révélé le défaut du § 7.2, sans lien avec un test existant. Aucun échec dans la version finale. |
| **Rapport** | `docs/RAPPORT_H2C_0_TESTS_REFERENCE.md` |

**Aucun commit, aucun push.** H2c-1 n'est pas commencé : en attente de votre validation explicite.

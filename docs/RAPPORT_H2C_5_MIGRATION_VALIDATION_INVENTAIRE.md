# GESTOK : H2c-5, migration de la validation des inventaires vers `RegistreStock`

| | |
|---|---|
| **Date** | 17-12-2026 |
| **Branche** | `feature/etats-stock-cmup` |
| **Commit de départ** | `46d38ea064ac52e44be16f196be2ceb1e2ddaa05`, identique à `origin/feature/etats-stock-cmup`, dépôt propre (vérifié avant toute intervention) |
| **Périmètre** | Validation des inventaires (`GestionInventaires::valider`) : écritures par `RegistreStock` et contrôles sur le registre relu sous verrou. Aucune autre règle métier n'est modifiée. |
| **Références** | `docs/RAPPORT_H2C_0_TESTS_REFERENCE.md` (§ 7.2), `docs/RAPPORT_H2C_1_REGISTRE_STOCK.md` (§ 6) |

---

## A. Diagnostic initial

### A.1 Le faux refus

Une validation d'inventaire démarrée pendant une livraison du même article était **refusée à tort** avec :
- « Validation impossible : certaines lignes doivent être motivées ou recomptées… » ;
- et, en détail, « Le stock disponible a été modifié hors mouvement depuis le comptage : nouveau comptage requis ».

Le refus était sûr, puisque rien n'était écrit, et une nouvelle tentative réussissait. Mais l'opération légitime était rejetée. Constaté en H2c-0 sur MariaDB 10.11 et MySQL 8.0.33 (isolation `REPEATABLE-READ`), et reproduit à nouveau en H2c-5 avant la correction (§ C.2).

### A.2 Chemin d'exécution initial

`PUT inventaires/{id}/valider`, puis `InventaireController::valider` (`authorize('decider')` : ValidateurInventaire, rôle ET permission, sans participation), puis `GestionInventaires::valider` dans `DB::transaction(..., 3)` :

| # | Opération | Type de lecture |
|---|---|---|
| 1 | Inventaire verrouillé (`verrouiller`) | Verrouillante (à jour) |
| 2 | `refuserAutoDecision`, puis `Perimetre::aParticipe` | **Ordinaire** : fige l'image de lecture de la transaction |
| 3 | Lignes verrouillées (`lockForUpdate`) | Verrouillante |
| 4 | Articles verrouillés (`Article::whereIn()->lockForUpdate()`), après attente du verrou tenu par une livraison | Verrouillante (projection à jour) |
| 5 | `AnalyseInventaire::controler` : `LectureStock::etat` (registre), `variationApres`, `mouvementsApres` | **Ordinaires** : image figée en 2, antérieure à la livraison |
| 6 | Écritures : `MouvementStock::create(AJUSTEMENT)` et comparaison-écriture `Article::whereKey()->where('stock_disponible', …)->update(...)` | **Écritures directes (migrées)** |
| 7 | Lignes, journal (`AJUSTEMENT`, `REGULARISATION_*`, `VALIDATION`), statut `VALIDE` | Non stock |

### A.3 Origine technique exacte

- En `REPEATABLE-READ`, InnoDB fixe l'image de lecture d'une transaction à sa **première lecture ordinaire** (étape 2).
- Les lectures verrouillantes (étapes 3 et 4) voient les données validées les plus récentes. Les lectures ordinaires (étape 5) voient l'image figée.
- Le contrôle de cohérence comparait donc une projection **à jour** (10 − 3 = 7) avec un registre et une variation depuis le comptage **périmés** (registre 10, variation 0). L'égalité « projection − stock opérationnel = variation » échouait : 7 − 10 = −3, alors que la variation lue était 0.
- **Ancien instantané réutilisé :** les trois lectures de `LectureStock` dans `controler`, appelées pendant la validation.
- **Accès directs contournant le registre :** la création du mouvement et la comparaison-écriture de l'étape 6.

## B. Modifications

### B.1 Fichiers modifiés

| Fichier | Méthode | Changement | Justification |
|---|---|---|---|
| `app/Inventaires/GestionInventaires.php` | `valider` | Articles verrouillés par `RegistreStock::verrouiller` ; contrôles avec le registre ; écritures par `ajusterParInventaire` et `realignerProjectionParInventaire` ; `ConflitDeStock` converti en `RefusInventaire` avec le **message d'origine** ; imports `MouvementStock` et `OrigineMouvement` retirés (inutilisés) | Migration et correction |
| `app/Inventaires/AnalyseInventaire.php` | `controler` | Paramètre **optionnel** `?RegistreStock $registre`. S'il est fourni, registre, projection, variation et nombre de mouvements depuis le comptage sont lus par le registre, sous verrou. Sinon (écrans), les lectures `LectureStock` sont **inchangées**. | Relecture après verrou sans changer les écrans ; aucune seconde implémentation des contrôles |
| `app/Stock/RegistreStock.php` | `variationDepuis` (**nouvelle**, lecture seule) | Variation signée et nombre des mouvements postérieurs à un mouvement de référence, en lecture `LOCK IN SHARE MODE` ; verrou de l'article exigé. **Aucune méthode existante modifiée.** | **Nécessité démontrée :** `etat()` fournissait déjà le registre et la projection à jour, mais pas la variation depuis le comptage, indispensable aux contrôles 1 et 2 |
| `tests/Feature/Stock/H2c0ConcurrenceTest.php` | `test_cible_h2c5_…` | Retrait du `markTestSkipped` | Activation prévue dès H2c-0 (« à activer avec H2c-5 ») ; aucune assertion modifiée |
| `tests/Feature/Stock/H2c5ValidationInventaireTest.php` | — | **Créé** (2 tests) | Caractérisation et structure |
| `tests/Feature/Stock/H2c5ValidationInventaireTransactionsTest.php` | — | **Créé** (3 tests) | Concurrence principale, interblocages |
| `docs/RAPPORT_H2C_5_MIGRATION_VALIDATION_INVENTAIRE.md` | — | Créé | Présent rapport |

**Non modifiés :**
- les contrôleurs migrés en H2c-2 à H2c-4 (`ArticleController`, `CommandeController`, `DemandeController`) ;
- `InventaireController`, `Perimetre`, `LectureStock` ;
- les modèles, migrations, routes, vues, rôles et permissions.

### B.2 Utilisation de `RegistreStock` et relecture après verrouillage

```php
$registre = new RegistreStock();                                   // nouvelle instance à chaque tentative
$articles = $registre->verrouiller($comptees->pluck('article_id')); // croissant, FOR UPDATE
$controles = $this->analyse->controler($comptees, $articles, $registre);
//   pour chaque ligne : $registre->etat($id)              → registre et projection relus sous verrou
//                       $registre->variationDepuis($id, $ligne->dernier_mouvement_id) → variation et nombre, sous verrou
$origine = OrigineOperation::inventaire($i, $par->id, $jour);
foreach ($comptees->sortBy('article_id') as $ligne) {
    if ($ecart !== 0) { $mouvementId = $registre->ajusterParInventaire($ligne, $ecart, $c['projection'], $origine)->id; }
    if ($effective)   { $registre->realignerProjectionParInventaire($ligne, $c['projection'] + $ecart); }
}   // ConflitDeStock → RefusInventaire « … a changé pendant la validation : recommencez. »
```

**Ordre garanti :**
1. transaction (appelant, 3 tentatives) ;
2. nouveau registre ;
3. inventaire, puis lignes, puis articles verrouillés (articles par identifiant croissant) ;
4. relecture du registre **après** les verrous, par des lectures verrouillantes (`FOR UPDATE` sur l'article, `LOCK IN SHARE MODE` sur les mouvements) ;
5. décisions sur cet état ;
6. écritures par le registre ;
7. lignes, journal et statut.

**Les décisions n'utilisent aucune donnée chargée avant le verrou :**
- les champs des lignes (stock théorique, stock opérationnel, dernier mouvement, écart) proviennent de la lecture verrouillante de l'étape 3 ;
- registre, projection et variation sont relus par le registre ;
- les modèles `Article` rendus par `verrouiller` ne servent qu'à l'identification.

**Équivalence des écritures :**
- l'ajustement (`AJUSTEMENT` signé, motif « Ajustement d'inventaire … (surplus|manque) », origine `INVENTAIRE`, `inventaire_ligne_id`, auteur, date du jour) est identique, champ par champ, à l'ancien `MouvementStock::create`. Le mouvement est créé par le modèle, donc les crochets sont conservés (gel du coût, contrôles d'origine et de sens) ;
- la projection est déplacée de l'écart par comparaison-écriture. En cas de réalignement effectif, elle est ensuite alignée sur le registre relu, ce qui donne la même valeur finale que l'ancienne écriture unique (registre après ajustement) ;
- une régularisation demandée mais sans effet (projection déjà égale au registre) n'écrit rien, comme avant.

## C. Tests

### C.1 Tests ajoutés

| Test | Objet |
|---|---|
| `H2c5ValidationInventaireTest::test_ecritures_exactes_surplus_manque_ecart_nul_realignement_journal_et_cmup` | Un seul inventaire : surplus +2, manque −3 (CMUP 130), écart nul, ligne réalignée (écart historique +4). Champs des 3 ajustements, `mouvement_id` des lignes, projections, réalignement 14 → 9, journal (3 `AJUSTEMENT`, 1 `REGULARISATION_PROJECTION`, 1 `VALIDATION`), statut, message, redirection, CMUP inchangé, valeur 390. |
| `H2c5ValidationInventaireTest::test_la_validation_ecrit_et_controle_par_le_registre` | Structure : appels au registre présents ; plus de `MouvementStock::`, ni d'écriture ou de comparaison directe sur `stock_disponible`, ni `increment(`, `decrement(`, `Article::whereIn` ou `Article::whereKey`. La clé `stock_disponible` des données du journal reste présente, car ce n'est pas une écriture. |
| `H2c5ValidationInventaireTransactionsTest::test_validation_pendant_une_livraison_registre_relu_apres_le_verrou_sans_faux_refus` | **Scénario principal, deux processus** (§ C.4) |
| `…::test_interblocage_transitoire_validation_rejouee_sans_doublon` | Interblocage après un premier ajustement écrit : rejoué, puis 2 ajustements, 2 journaux `AJUSTEMENT` et 1 `VALIDATION`, sans doublon |
| `…::test_interblocage_persistant_trois_tentatives_aucune_ecriture` | 3 tentatives, puis échec : aucun mouvement, stocks inchangés, statut `A_VALIDER`, aucun journal |

Test cible activé : `H2c0ConcurrenceTest::test_cible_h2c5_validation_d_inventaire_simultanee_reussit_sans_relance`.

### C.2 Avant la migration (MariaDB 10.11.14, exécutés)

| Commande | Résultat |
|---|---|
| Fichiers H2c-5 | **2 réussis, 3 échecs** : le test structurel (attendu, post-migration) et le **test de concurrence (faux refus reproduit**, sortie du processus : `"error":"Validation impossible : certaines lignes doivent être motivées ou recomptées…"`). Un 3e échec au premier passage venait du **jeu d'essai** du test de caractérisation (mauvais noms de champs pour demander une régularisation : `regularisation_presente` et `regularisation` attendus) ; corrigé, puis réussi sur le code d'origine. |
| `tests/Feature/Inventaire` + `tests/Feature/Stock` | **168 réussis, 1 ignoré** (test cible H2c-5), 2 échecs = les 2 nouveaux tests H2c-5 attendus |

### C.3 Après la migration (exécutés)

**MariaDB 10.11.14**

| Commande | Résultat |
|---|---|
| Fichiers H2c-5 | **5 / 5**. Un passage intermédiaire a échoué sur le test structurel, dont le filtre était trop large (il interdisait la clé `'stock_disponible'` des données du journal) ; filtre resserré sur les écritures réelles. |
| `tests/Feature/Inventaire` + `tests/Feature/Stock` | **171 réussis, 0 ignoré, 0 échec** (1 500 assertions) |
| `H2c5ValidationInventaireTransactionsTest` rejoué 2 fois | 3 / 3 à chaque passage |
| `php artisan test` (suite complète) | **1 158 réussis, 0 ignoré, 2 échecs** (9 409 assertions). Les 2 échecs sont historiques (Breeze : `AuthenticationTest::test_users_can_logout`, `ExampleTest`). Total = 1 152 (H2c-4) + 5 nouveaux + 1 activé. |

**MySQL 8.0.33** (instance jetable locale, port 3308, arrêtée ensuite)

| Campagne | Résultat |
|---|---|
| `tests/Feature/Stock` | **86 / 86** (748 assertions), aucun ignoré |
| `tests/Feature/Inventaire` | 85 / 85 |
| `tests/Feature/L14` (livraison et concurrence) | 205 / 205 |
| `Finalisation/CommandesTest`, `ReceptionCommandeConcurrenceTest` | 7 / 7, 2 / 2 |
| `Evolution/Lot2HistoriqueRejetsTest` (quantités accordées après rejet) | 15 / 15 |
| `Consolidation/QuantitesAccordeesSansAccordTest` | 1 / 1 |
| `tests/Feature/Etats` (CMUP, valorisation, ajustements dans les états) | 68 / 68 |
| `H2c5ValidationInventaireTransactionsTest` rejoué 2 fois | 3 / 3 à chaque passage |

**Non exécutée :** la suite complète sur MySQL 8 (seules les campagnes ci-dessus). Aucun test ignoré ni désactivé n'est compté comme réussi.

### C.4 Concurrence (scénario principal, deux processus, données persistées)

1. Livraison de 3 sur l'article A dans une transaction ouverte (verrou de A tenu).
2. Validation lancée dans **un autre processus** (autre connexion). Le test vérifie qu'elle attend (processus encore actif après 0,8 s).
3. La livraison est validée : la validation obtient le verrou, relit le registre (7 / 7) et décide.
4. **Résultat** : « Inventaire validé : 2 mouvement(s) d'ajustement… » ; A = 10 − 3 − 2 = **5 / 5** (stock disponible et registre) ; B = 11 / 11 ; ajustements −2 et +1 ; 2 journaux `AJUSTEMENT` et 1 `VALIDATION`.

Ce résultat vaut **sur MariaDB et sur MySQL 8**. Le test cible de H2c-0, qui reproduit le même scénario, est actif et réussi sur les deux moteurs. Le test « tolérant » de H2c-0, qui acceptait le faux refus, emprunte désormais la branche « succès direct ».

## D. Mesures

Banc de mesure **hors dépôt**, sans mécanisme ajouté à l'application : `/tmp/claude-0/s/990126568979/scratchpad/h2c5/MesureConcurrenceH2c5Test.php`. Il relève les compteurs du moteur avant et après chaque scénario :
- `Innodb_row_lock_waits` et `Innodb_row_lock_time` (ms), sur les deux moteurs ;
- les interblocages : `Innodb_deadlocks` sur MariaDB, `INNODB_METRICS.lock_deadlocks` sur MySQL 8.

Ces compteurs sont globaux au serveur, qui n'est utilisé que par le banc pendant la mesure.

| Mesure | MariaDB 10.11.14 | MySQL 8.0.33 |
|---|---|---|
| **A. Validation pendant une livraison** (verrou tenu environ 0,8 s par le test) : résultat | Validée, 5 / 5 | Validée, 5 / 5 |
| Attentes de verrou de ligne (moteur) | 1 | 1 |
| Temps d'attente de verrou (moteur) | 760 ms | 771 ms |
| Attente observée côté test (lancement du processus, puis validation de la livraison) | 0,987 s | 0,977 s |
| Fin de la validation après la validation de la livraison | 11 ms | 33 ms |
| Interblocages | 0 | 0 |
| **B. 5 séries : 1 validation (5 articles) et 5 livraisons des mêmes articles, lancées à la suite** | 5 validées, 25 livraisons réussies, 0 refus, 0 erreur, 0 incohérence registre / projection | Idem |
| Durée par série | 0,70 à 0,89 s | 0,70 à 0,86 s |
| Attentes de verrou (moteur) | 0 | 0 |
| Interblocages | 0 | 0 |

**Tentatives :**
- aucun interblocage réel n'a été mesuré, donc chaque opération a abouti en **une seule tentative** ;
- les reprises (2e et 3e tentatives) sont démontrées par les tests d'interblocage simulé (§ C.1).

**Limites :**
1. **Le scénario B n'a pas produit de contention réelle :**
   - le lanceur de processus des tests démarre les requêtes l'une après l'autre (chacune attend son propre démarrage) ;
   - chaque requête dure quelques millisecondes ;
   - le moteur n'a donc mesuré aucune attente.

   Une charge réellement simultanée et soutenue n'a pas été mesurée.
2. **Le nombre de tentatives Laravel n'est pas observable directement dans les processus séparés :** il est déduit du compteur d'interblocages du moteur (0).
3. **Instances locales jetables**, sans charge concurrente, non représentatives d'un serveur de production.
4. **Aucune différence de comportement** observée entre MariaDB et MySQL 8 : mêmes résultats, attentes du même ordre.

## E. Régressions

| Vérification | Résultat |
|---|---|
| **Règles métier des inventaires** (statuts, non-auto-validation, idempotence, motifs obligatoires, lignes non comptées, refus si le stock deviendrait négatif, plancher du comptage) | `tests/Feature/Inventaire` réussi en entier sur MariaDB et MySQL 8 (dont `InventaireValidationTest`, `InventaireCircuitTest`, `InventaireCorrectionsFinalesTest`, `InventaireComptageTest`) |
| **Refus réels toujours détectés** (projection écrasée hors mouvement, registre modifié, ligne bloquante) | `InventaireValidationTest::test_projection_ecrasee_apres_comptage_bloque_la_validation`, `test_validation_atomique_une_ligne_bloquante_annule_tout`, `RegistreStockTransactionsTest::test_incoherence_reelle_detectee_sous_verrou` |
| **Droits** | `InventaireSecuriteTest` (rôle ET permission, périmètres, journal en ajout seul) inchangé et réussi |
| **Messages et redirections** | Message de succès et message de conflit identiques ; redirection vers la fiche de l'inventaire (test de caractérisation) |
| **Quantités accordées après rejet** (demandes) | Non concernées par H2c-5 ; `Lot2HistoriqueRejetsTest`, `CorrectifsFinauxTest::test_d4_…` et `QuantitesAccordeesSansAccordTest` réussis (suite complète MariaDB, et MySQL 8 pour les deux premiers et le troisième). Les quantités **comptées** d'un inventaire rejeté puis repris sont conservées (`InventaireCircuitTest::test_rejet_exige_un_motif_puis_correction_et_resoumission`). |
| **Mouvements et CMUP** | Champs des ajustements identiques ; manque sorti au CMUP courant, surplus au CMUP courant, coût inconnu conservé (`InventaireValidationTest::test_cmup_…`) ; états des ajustements (`InventaireEtatsAjustementsTest`, `tests/Feature/Etats`) réussis |
| **Réception, livraison, mise au rebut** | Tests H2c-2 à H2c-4, `L14`, `CommandesTest`, `ReceptionCommandeConcurrenceTest` réussis ; contrôleurs non modifiés |
| **Écrans d'inventaire** | `controler()` sans registre : comportement inchangé (tests d'affichage de `tests/Feature/Inventaire` réussis) |

## F. Conclusion

**Points corrigés :**
- La validation d'inventaire écrit le stock **exclusivement par `RegistreStock`** : ajustements et réalignement par comparaison-écriture.
- Les contrôles de cohérence utilisent le registre **relu après l'obtention des verrous**, par des lectures verrouillantes.
- Le **faux refus de H2c-0** est corrigé : le scénario est reproduit avant (échec), puis corrigé après, avec deux processus, sur MariaDB **et** MySQL 8.
- Atomicité, reprise après interblocage transitoire (sans doublon) et échec propre après 3 tentatives sont démontrés.

**Points restant à traiter (hors H2c-5) :**
- H2c-6 : stock initial (paramétrage, régularisation) et création d'article ;
- H2c-7 : contrôle final des écritures hors registre ;
- H2d : gardes des modèles.
- `CoutStockInitial::figerAuPremierMouvement` lit encore l'existence d'un mouvement par une lecture ordinaire (signalé en H2c-1, hors périmètre).

**Réserves :**
- deux composants partagés ont dû évoluer, avec un impact limité et justifié : `RegistreStock::variationDepuis` (lecture seule, nouvelle) et le paramètre **optionnel** de `AnalyseInventaire::controler` (écrans inchangés) ;
- les mesures de contention restent limitées par l'environnement (§ D, limite 1) ;
- la suite complète n'a pas été exécutée sur MySQL 8.

**État Git :**
- branche `feature/etats-stock-cmup`, HEAD `46d38ea` (identique à la branche distante) ;
- fichiers suivis modifiés : `app/Inventaires/AnalyseInventaire.php`, `app/Inventaires/GestionInventaires.php`, `app/Stock/RegistreStock.php`, `tests/Feature/Stock/H2c0ConcurrenceTest.php` ;
- fichiers non suivis : `tests/Feature/Stock/H2c5ValidationInventaireTest.php`, `tests/Feature/Stock/H2c5ValidationInventaireTransactionsTest.php`, `docs/RAPPORT_H2C_5_MIGRATION_VALIDATION_INVENTAIRE.md` ;
- **aucun commit, aucun push** ; `git diff --check` sans défaut ; aucune migration.

**H2c-5 est terminé et prêt pour revue.** H2c-6, H2c-7 et H2d ne sont pas commencés.

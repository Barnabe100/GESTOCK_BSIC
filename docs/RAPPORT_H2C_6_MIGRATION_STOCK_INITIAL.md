# GESTOK : H2c-6, migration du stock initial et de la création d'articles vers `RegistreStock`

| | |
|---|---|
| **Date** | 17-12-2026 |
| **Branche** | `feature/etats-stock-cmup` |
| **Commit** | `46d38ea064ac52e44be16f196be2ceb1e2ddaa05`, identique à `origin/feature/etats-stock-cmup` |
| **État de départ** | Modifications H2c-5 présentes et non commitées (4 fichiers suivis modifiés, 3 non suivis), conformes à l'attendu. Leur empreinte a été relevée avant toute intervention et vérifiée à la fin (§ E.4). |
| **Périmètre** | Création d'article, paramétrage du stock initial et régularisation d'un stock initial négatif. Aucune règle métier n'est modifiée. |

---

## A. Diagnostic initial

### A.1 Points d'entrée et écritures

| Point d'entrée | Écriture actuelle | Mécanisme utilisé | Action H2c-6 |
|---|---|---|---|
| `ArticleController::store` (`POST /articles`, `can:gerer-stock`) | Création à stock initial et stock disponible nuls (H2b) | `Article::create([... 'stock_initial' => 0, 'stock_disponible' => 0 ...])`, **sans transaction** | `RegistreStock::creerArticle` dans `DB::transaction(..., 3)` |
| `ArticleController::parametrerStock` (`PUT /articles/{id}`, fenêtre « Stock », `can:gerer-stock`) | Stock initial et stock disponible écrits ensemble, uniquement sans mouvement ni écart | Verrou direct (`lockForUpdate`) ; règles H2b recodées dans le contrôleur ; « a des mouvements ? » par **lecture ordinaire** (`MouvementStock::where()->exists()`) ; `$article->update($valeurs)` | `RegistreStock::verrouiller`, puis `definirStockInitial` (mêmes règles, existence des mouvements relue sous verrou) ; prix et seuil par `update` ; refus traduits en **messages d'origine** |
| `RegularisationStockInitial::regulariser` (écran `POST /articles/{id}/stock-initial/regulariser`, commande `gestok:stock:stocks-initiaux-negatifs`) | Stock initial négatif vers une valeur ≥ 0 ; stock disponible **non** modifié (P-D5) ; journal | Verrou direct ; `forceFill()->save()` sous le drapeau `enCours` (levée de la garde `Article::saving`) ; transaction en **1 tentative** | `verrouiller`, puis `regulariserStockInitialNegatif` ; journal, droits et motif inchangés ; **3 tentatives** (§ B.3) |

**Autres écritures recherchées, aucune trouvée :** aucun import, seeder applicatif, observateur, événement ni tâche planifiée n'écrit `stock_initial` ou `stock_disponible`. Les commandes `CoutsStockInitial` et `CoutStockInitial::corriger` ne touchent que la **valorisation** (coût), pas les quantités : elles sont hors du périmètre.

**Écritures directes sur `stock_disponible`** : dans `parametrerStock` (`$valeurs['stock_disponible']`) et dans `store` (valeur 0). **Créations directes de mouvements** : aucune dans ces chemins.

### A.2 Pas de mouvement d'initialisation

Le stock initial est un **attribut de l'article**, qui ouvre le registre. Ni la création, ni le paramétrage, ni la régularisation ne créent de mouvement. Ce comportement existant est **conservé** ; aucune règle nouvelle n'a été inventée.

### A.3 Gel du coût initial (`CoutStockInitial`)

- **`figerAuPremierMouvement`**, appelé par `MouvementStock::creating` avant chaque création de mouvement :
  - si aucun mouvement n'existe pour l'article, lecture **ordinaire** `MouvementStock::where()->exists()` ;
  - alors `UPDATE articles SET cout_stock_initial = prix_unitaire, cout_stock_initial_fige_le = NOW() WHERE id = ? AND cout_stock_initial_fige_le IS NULL AND stock_initial > 0`.
- **`figerAuParametrage`**, appelé après le paramétrage : sans effet depuis H2b, car le stock initial n'est plus modifiable après le premier mouvement. L'appel est conservé.

**Analyse de la lecture ordinaire signalée en H2c-1 :**
1. **Elle n'intervient pas dans les chemins de H2c-6**, qui ne créent aucun mouvement.
2. **Ailleurs, elle est sans conséquence.** Si deux premiers mouvements sont concurrents, le second, qui attend le verrou de l'article, peut ne pas voir le premier dans son image de lecture. Mais sa mise à jour est conditionnée par `cout_stock_initial_fige_le IS NULL`, condition réévaluée sur les données à jour au moment de l'`UPDATE` : elle ne s'applique donc plus. Le coût est figé **une seule fois**, au prix du premier mouvement.
3. **Démontré** par `test_deux_premiers_mouvements_simultanes_cout_fige_une_seule_fois` (deux processus, prix de la fiche modifié entre les deux opérations), réussi **avant et après** H2c-6, sur MariaDB et MySQL 8.

**Aucune correction du mécanisme n'est donc nécessaire** ; il n'a pas été modifié.

### A.4 Double initialisation

- **Création :** toujours à 0 / 0 ; une valeur de stock transmise est refusée (`stock_disponible`) ou ignorée (`stock_initial`), comme en H2b. Aucun mouvement, donc aucun doublon possible.
- **Paramétrage :** la règle existante (H2b, validée) **permet** de modifier le stock initial tant que l'article n'a aucun mouvement et reste cohérent, et le **refuse** dès le premier mouvement. Le registre applique exactement cette règle, avec l'existence des mouvements relue **sous verrou**. Aucune règle « une seule initialisation » n'a été ajoutée.
- **Régularisation :** seulement si le stock initial est négatif. Une seconde régularisation est refusée (« … n'est pas négatif »), y compris en concurrence (`H2c0ConcurrenceTest::test_deux_regularisations_simultanees_…`).

## B. Modifications

### B.1 Fichiers modifiés et créés

| Fichier | Méthodes | Changement |
|---|---|---|
| `app/Http/Controllers/ArticleController.php` | `store` | `DB::transaction(fn () => (new RegistreStock())->creerArticle([...]), 3)`. Les mêmes attributs sont transmis ; le registre force le stock initial et le stock disponible à 0. |
| | `parametrerStock` | `verrouiller` (article absent : 404 comme `firstOrFail`) ; contrôle du stock disponible transmis inchangé ; `definirStockInitial` si la valeur change ; `RefusStockInitial` traduit en `ValidationException` sur `stock_initial` ; prix et seuil par `$article->update([...])` ; `refresh()`, puis `figerAuParametrage` (inchangé) |
| | `messageRefusStockInitial` (nouvelle, privée) | Messages **identiques** à ceux de H2b (négatif, négatif existant, mouvements, divergence avec les deux valeurs) |
| | imports | `RefusStockInitial` ajouté ; `MouvementStock` retiré (plus utilisé) |
| `app/Stock/RegularisationStockInitial.php` | `regulariser` | `verrouiller`, puis `regulariserStockInitialNegatif` (qui renvoie l'ancienne valeur pour le journal) ; `PAS_NEGATIF` traduit en message d'origine ; journal identique ; `DB::transaction(..., 3)`. Le drapeau `enCours` n'est plus positionné (commentaire ajouté ; `Article::saving` le lit toujours) |
| `tests/Feature/Stock/H2c0ReferenceEcrituresTest.php` | `test_regularisation_echec_a_l_ecriture_du_stock_initial_journal_annule` | **Point de panne déplacé**, assertions inchangées (§ E.3) |
| `tests/Feature/Stock/H2c6StockInitialTest.php` | — | Créé (7 tests) |
| `tests/Feature/Stock/H2c6StockInitialTransactionsTest.php` | — | Créé (7 tests) |
| `docs/RAPPORT_H2C_6_MIGRATION_STOCK_INITIAL.md` | — | Présent rapport |

**Non modifiés :**
- `RegistreStock` : les méthodes `creerArticle`, `definirStockInitial` et `regulariserStockInitialNegatif`, prévues en H2c-1, suffisent ;
- `CoutStockInitial` (§ A.3), les modèles, migrations, routes, vues, rôles et permissions ;
- `ArticleController::miseRebut` (H2c-2) ;
- `CommandeController` (H2c-3), `DemandeController` (H2c-4), `GestionInventaires` et `AnalyseInventaire` (H2c-5).

### B.2 Utilisation de `RegistreStock`

- **Création :** `creerArticle` exige une transaction, refuse un stock fourni non nul et crée l'article à 0 / 0 par le modèle. La garde `Article::saving` et le premier paramétrage (`parametre_le`) s'appliquent donc comme avant.
- **Paramétrage :** `definirStockInitial` relit l'état sous verrou (`etat()` : article `FOR UPDATE`, mouvements `LOCK IN SHARE MODE`), applique les règles H2b **dans le même ordre**, puis écrit stock initial et stock disponible ensemble, par comparaison-écriture.
- **Régularisation :** `regulariserStockInitialNegatif` relit sous verrou, vérifie que le stock initial est négatif, puis écrit le stock initial seul par comparaison-écriture. Le stock disponible n'est pas touché.

### B.3 Transactions et verrous

- La transaction appartient toujours à l'appelant ; le registre n'en ouvre, n'en valide ni n'en annule aucune.
- Un seul article à la fois dans ces chemins, verrouillé par le registre avant toute écriture.
- Une nouvelle instance de `RegistreStock` est créée dans la fermeture de transaction, donc à chaque tentative.

**Tentatives :**

| Chemin | Avant | Après |
|---|---|---|
| Paramétrage | 3 | 3 |
| Création | Aucune transaction | Transaction à 3 tentatives (indispensable : le registre exige une transaction) |
| Régularisation | 1 | **3** |

Le passage à 3 tentatives pour la régularisation est une évolution technique, sans effet métier. Elle répond à l'exigence de reprise après interblocage formulée pour cette phase (§ 7.2 de la demande), et aligne la régularisation sur les autres écritures de stock.

## C. Stock initial et CMUP

| Comportement conservé | Vérification exécutée |
|---|---|
| Création à 0 / 0, sans mouvement ; stock initial injecté ignoré ; stock disponible injecté refusé avec le message H2b ; prix et seuil enregistrés ; `parametre_le` renseigné ; message « Article créé avec succès » ; redirection vers la liste | `test_creation_toujours_a_zero_…` |
| Paramétrage avant le premier mouvement : stock initial et stock disponible égaux (25 / 25), aucun mouvement, coût « provisoire » ; nouveau paramétrage permis tant qu'aucun mouvement (20 / 20) | `test_parametrage_avant_le_premier_mouvement_…` |
| Premier mouvement : coût figé au prix de la fiche (1 500), CMUP 1 500, registre = stock disponible = 18 | Idem |
| Refus avec messages **identiques** : après mouvement, divergence (« Le stock disponible (7) diffère déjà du stock initial (10) … »), négatif, négatif existant, stock disponible transmis ; rien n'est écrit | `test_refus_du_parametrage_…` |
| Régularisation : stock initial −5 → 3, stock disponible inchangé (4), journal, redirection vers la fiche avec son message ; seconde régularisation refusée ; Gestionnaire 403 | `test_regularisation_…` |
| Échec en cours de paramétrage (après l'écriture du stock initial) ou de régularisation (au journal) : tout est annulé | `test_echec_pendant_le_parametrage_…`, `test_echec_pendant_la_regularisation_…` |

**Aucun mouvement n'est créé** par ces chemins, avant comme après. Il n'existe pas de mouvement d'initialisation à dédoublonner.

## D. Concurrence

Tous les scénarios s'exécutent avec un **second processus** (autre connexion, vraies routes HTTP) et vérifient les données persistées.

| Scénario | Résultat (MariaDB et MySQL 8) |
|---|---|
| Deux paramétrages simultanés du même article (25, puis 30) | Le second attend le verrou, relit (25 / 25, aucun mouvement), puis s'applique : 30 / 30, prix 120, aucun écart, aucun mouvement, aucune mise à jour perdue |
| Paramétrage (25, prix 1 500), puis première livraison concurrente (4) | La livraison attend, puis sort du stock paramétré : 25 / 21 / registre 21 ; coût figé une fois à 1 500 |
| Première livraison, puis paramétrage concurrent | Le paramétrage attend, relit sous verrou, voit le mouvement et refuse (`stock_initial`) : 10 / 6 |
| Deux premiers mouvements simultanés (rebut, puis livraison), prix modifié entre les deux | Coût figé **une seule fois**, à 100 (prix du premier mouvement), date de gel inchangée ; 15 / 15 |
| Deux régularisations simultanées | Couvert par `H2c0ConcurrenceTest` (réussi) : la seconde est refusée, un seul journal |

**Interblocages :** aucun interblocage réel n'a été rencontré dans ces scénarios ; chaque opération a abouti en une tentative. Les reprises sont démontrées par des interblocages **simulés** :

| Chemin | Transitoire (1er échec) | Persistant |
|---|---|---|
| Création | 2 tentatives, **une seule** création, 0 / 0 | 3 tentatives, aucun article, transaction refermée |
| Paramétrage | 2 tentatives, 25 / 25, prix 150 | 3 tentatives, rien d'écrit (25 / 25, prix 150 conservés) |
| Régularisation | 2 tentatives, −5 → 3, stock disponible 4, **un seul** journal | 3 tentatives, rien d'écrit (−5 / 4, aucun journal supplémentaire) |

## E. Tests et régressions

### E.1 Tests ajoutés (14)

- **`H2c6StockInitialTest` (7) :**
  - création ;
  - paramétrage, gel du coût et CMUP ;
  - refus ;
  - régularisation ;
  - échec du paramétrage ;
  - échec de la régularisation ;
  - test structurel (passage par le registre, absence d'écriture directe dans les trois chemins).
- **`H2c6StockInitialTransactionsTest` (7) :**
  - interblocages de la création, du paramétrage et de la régularisation ;
  - les 4 scénarios de concurrence du § D.

### E.2 Exécutions

**Avant la migration (code d'origine, MariaDB) :**

| Commande | Résultat |
|---|---|
| Fichiers H2c-6 | **11 réussis, 3 échecs attendus par construction** : le test structurel ; la reprise de la **création** (aucune transaction avant) ; la reprise de la **régularisation** (1 seule tentative avant) |
| `tests/Feature/Stock`, `Etats`, `LotE`, `Evolution/AnomaliesFinalesTest`, `Consultant`, `Inventaire` | **331 réussis**, 3 échecs = les 3 tests H2c-6 ci-dessus |

**Après la migration (MariaDB 10.11.14) :**

| Commande | Résultat |
|---|---|
| Fichiers H2c-6 et `H2c0ReferenceEcrituresTest` | **22 / 22** |
| Même campagne qu'avant | **334 / 334** (3 854 assertions) |
| `H2c6StockInitialTransactionsTest` (2e passage) | 7 / 7 |
| `php artisan test` (suite complète) | **1 172 réussis, 0 ignoré, 2 échecs** (9 515 assertions). Les 2 échecs sont historiques (Breeze : `AuthenticationTest::test_users_can_logout`, `ExampleTest`). Total = 1 158 (H2c-5) + 14. |

**Après la migration (MySQL 8.0.33**, instance jetable locale, port 3308, arrêtée ensuite) :

| Campagne | Résultat |
|---|---|
| `tests/Feature/Stock` (dont H2c-6) | **100 / 100** |
| `tests/Feature/Inventaire` | 85 / 85 |
| `tests/Feature/Etats` (CMUP, coût du stock initial, valorisation) | 68 / 68 |
| `tests/Feature/LotE` (création et codification des articles) | 22 / 22 |
| `Evolution/AnomaliesFinalesTest` | 8 / 8 |
| `tests/Feature/Consultant` | 51 / 51 |
| `tests/Feature/L14` | 205 / 205 |
| `Finalisation/CommandesTest`, `ReceptionCommandeConcurrenceTest` | 7 / 7, 2 / 2 |
| `Evolution/Lot2HistoriqueRejetsTest` | 15 / 15 |
| `H2c6StockInitialTransactionsTest` (2e passage) | 7 / 7 |

**Non exécutée :** la suite complète sur MySQL 8. Aucun test n'est ignoré dans les campagnes ci-dessus.

### E.3 Adaptation d'un test existant (justifiée)

`H2c0ReferenceEcrituresTest::test_regularisation_echec_a_l_ecriture_du_stock_initial_journal_annule` simulait la panne par un crochet `Article::saving`. Depuis H2c-6, le stock initial est écrit par le registre au moyen d'une requête conditionnelle, qui ne déclenche pas les événements du modèle, si bien que le crochet n'est plus atteint.

La panne est désormais simulée à la création du journal, qui suit l'écriture du stock dans la même transaction. Le test vérifie la même garantie, sans changement d'assertion : stock initial −5, stock disponible 4, aucun journal. Il est réussi.

### E.4 Phases précédentes et intégrité de H2c-5

- **H2c-2 à H2c-5 :** tous leurs tests sont réussis (suite complète MariaDB, et dossier Stock sur MySQL 8). Leurs contrôleurs et services ne sont pas modifiés ; seule la méthode `miseRebut` d'`ArticleController` relève de H2c-2, et elle est inchangée.
- **Modifications H2c-5 intactes :** empreintes MD5 identiques pour les 7 fichiers H2c-5 (`AnalyseInventaire.php`, `GestionInventaires.php`, `RegistreStock.php`, `H2c0ConcurrenceTest.php`, les 2 tests H2c-5 et leur rapport), et `git diff` de ces fichiers identique à celui relevé avant H2c-6.
- **Quantités accordées après rejet :** non concernées ; `Lot2HistoriqueRejetsTest` réussi sur MariaDB (suite complète) et MySQL 8.

## F. Réserves

- **Drapeau `RegularisationStockInitial::enCours` :** il n'est plus positionné. La garde `Article::saving` reste active pour toute écriture Eloquent du stock initial hors du registre, ce qui est voulu. Le nettoyage du drapeau et la reconnaissance du registre par les gardes relèvent de H2d.
- **Écriture du stock initial hors événements du modèle :** le registre applique lui-même les règles de la garde (négatif, négatif existant). `parametre_le` et le coût figé ne dépendent pas de ces écritures : `parametre_le` est géré lors de l'enregistrement du prix et du seuil.
- **Tentatives de la régularisation (1 → 3) :** évolution technique décrite au § B.3, à confirmer lors de la revue.
- **Mesures :** aucun interblocage réel n'a été observé ; les reprises sont démontrées par simulation. Pas de mesure de charge pour cette phase.
- **Suite complète MySQL 8** non exécutée (campagnes ciblées seulement).
- **`figerAuPremierMouvement`** garde sa lecture ordinaire. Elle est démontrée sans conséquence (§ A.3) et n'a pas été modifiée.

## G. Conclusion

**Points traités :**
- Les trois écritures du périmètre (création, paramétrage du stock initial, régularisation) passent par `RegistreStock`, sans écriture directe restante (test structurel).
- Le comportement métier est identique : valeurs, messages, redirections, droits, absence de mouvement d'initialisation, règles H2b, P-D5.
- Le test « a des mouvements ? » du paramétrage est désormais une lecture à jour sous verrou, ce qui supprime la fragilité signalée en H2c-0.
- Le gel du coût initial est cohérent sous concurrence (démontré).
- Atomicité, reprise après interblocage et échec propre après 3 tentatives sont démontrés pour les trois chemins.

**Restant à traiter :**
- H2c-7 : contrôle final des écritures hors registre ;
- H2d : gardes des modèles, dont le drapeau `enCours`.

**État Git :**
- HEAD `46d38ea` (identique à la branche distante) ; **aucun commit, aucun push**, aucune migration.
- Fichiers suivis modifiés :
  - H2c-5 : `app/Inventaires/AnalyseInventaire.php`, `app/Inventaires/GestionInventaires.php`, `app/Stock/RegistreStock.php`, `tests/Feature/Stock/H2c0ConcurrenceTest.php` ;
  - H2c-6 : `app/Http/Controllers/ArticleController.php`, `app/Stock/RegularisationStockInitial.php`, `tests/Feature/Stock/H2c0ReferenceEcrituresTest.php`.
- Fichiers non suivis :
  - H2c-5 : 2 tests et le rapport ;
  - H2c-6 : `tests/Feature/Stock/H2c6StockInitialTest.php`, `tests/Feature/Stock/H2c6StockInitialTransactionsTest.php`, `docs/RAPPORT_H2C_6_MIGRATION_STOCK_INITIAL.md`.
- `git diff --check` : aucun défaut.

**H2c-6 est terminé et prêt pour revue**, avec une réserve à confirmer : le passage de la régularisation à 3 tentatives. H2c-7 et H2d ne sont pas commencés.

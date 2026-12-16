# GESTOK : lot H2b, sécurisation du paramétrage des stocks (C-01)

| | |
|---|---|
| **Date** | 16-12-2026 |
| **Branche** | `feature/etats-stock-cmup` (base `7e771fb`, H2a) |
| **Périmètre** | Création d'un article (`ArticleController::store`) et paramétrage de son stock (`ArticleController::update`, fenêtre « Stock » et formulaire de modification) |
| **Références** | `docs/RAPPORT_H2_DIAGNOSTIC_REGISTRE_STOCK.md` (P-01, P-02, § 5.3, arbitrages P-D6 et P-D7), `docs/RAPPORT_H2A_DIAGNOSTIC_COHERENCE.md` |
| **Bases utilisées** | `gestok_test` (MariaDB 10.11.14, imposée par `phpunit.xml`) et instance MySQL 8.0.33 jetable (dossier temporaire de session). Aucune base réelle, aucune migration, aucune donnée modifiée. |

---

## 1. Anomalies initiales (état à `7e771fb`)

| Réf. H2 | Chemin | Anomalie |
|---|---|---|
| W1 / C-01 | `POST /articles` (`store`) | `stock_disponible` = valeur saisie (positive ou négative), sans mouvement. Un article pouvait naître avec un écart (stock initial 0, projection quelconque). |
| W2 / P-01 (C-01a) | `PUT /articles/{id}`, branche « Stock » | `stock_disponible` écrit librement depuis la requête (exemples du banc H2 : 15 → 999, puis −7), sans mouvement, sans journal, sans verrou. |
| W2 / P-02 (C-01b) | même chemin | `stock_initial` modifiable après des mouvements (10 → 50), ce qui réécrit les états passés. La projection n'était pas ajustée en conséquence. |
| W2 (secondaire) | même chemin | Écriture sans transaction ni verrou : une livraison ou une réception simultanée pouvait être écrasée (mise à jour perdue). Un stock de sécurité vide envoyait `null`, au risque d'une erreur serveur. Un champ absent dans une requête directe effaçait le prix. |
| — | formulaire de modification (`update`, branche classique) | `stock_disponible` n'y était pas écrit, mais une valeur injectée était ignorée sans rien signaler. |

## 2. Règles appliquées

### 2.1 Création

- `stock_disponible` ne figure plus dans la validation et n'est jamais lu pour l'écriture : l'article est créé à **0 / 0** (stock initial / stock disponible), comme avant pour le stock initial.
- Toute valeur transmise autre que `0` ou vide (requête directe, champ injecté) est **refusée explicitement**, avec un message rattaché à `stock_disponible`. Ce refus est signalé en même temps que les éventuelles erreurs de code (codification E5).
- Aucun mouvement n'est créé. Les autres champs (libellé, prix, stock de sécurité, catégorie, type, code) sont inchangés.
- Un `stock_initial` injecté continue d'être ignoré (forcé à 0), comme avant H2b.

### 2.2 Modification, règle 1 : `stock_disponible`

- Il n'est **jamais écrit depuis la requête**, ni dans la fenêtre « Stock » ni dans le formulaire de modification.
- Valeur transmise **différente** de la valeur enregistrée, y compris une valeur non entière : **refus explicite** (« Le stock disponible n'est pas modifiable dans le paramétrage… Pour corriger un écart, réalisez un inventaire. »). La requête est rejetée en bloc : aucun autre champ n'est écrit.
- Valeur **identique**, champ vide ou absent : sans effet. Aucune colonne n'est modifiée, ce que le test 5 vérifie colonne par colonne.
- Interface : le champ est affiché en lecture seule, désactivé et sans attribut `name`, donc non transmis. Un texte d'aide l'accompagne. **Le serveur reste la seule garantie.**

### 2.3 Modification, règle 2 : `stock_initial`

Dès que la valeur transmise diffère de la valeur enregistrée, les contrôles s'appliquent dans cet ordre :

1. nouvelle valeur négative : refus (règle existante) ;
2. stock initial actuel négatif : refus, correction par la régularisation tracée (règle existante, inchangée) ;
3. **au moins un mouvement** (quel qu'en soit le type) : refus (« … l'article a déjà des mouvements de stock. Une correction passe par un inventaire (ajustement tracé). ») ;
4. **divergence** (stock disponible ≠ stock initial actuel) : refus, en indiquant les deux valeurs et l'orientation vers l'inventaire ;
5. sinon (article **sans mouvement et cohérent**) : le stock initial prend la nouvelle valeur et le stock disponible la suit **dans la même écriture**.

Ce dernier point applique la recommandation validée du rapport H2 (§ 5.3) : l'article reste cohérent (registre = projection). **Ce n'est pas un réalignement**, puisqu'aucun écart n'existait.

Valeur vide ou identique : aucun changement. **Aucun réalignement automatique** dans aucun cas.

### 2.4 Modification, règle 3 : prix unitaire et stock de sécurité

- **Toujours modifiables**, y compris pour un article avec mouvements, en écart ou à stock initial négatif. Le test 10 le vérifie sur ces trois cas.
- Prix vidé : effacé (comportement existant conservé). Prix absent d'une requête directe : valeur conservée (auparavant, il était effacé).
- Stock de sécurité vide : valeur conservée (auparavant, `null` était envoyé). Les saisies non numériques sont refusées explicitement.
- Le gel du coût du stock initial (R-03) n'est pas modifié. L'appel à `CoutStockInitial::figerAuParametrage` est conservé ; il n'a plus d'effet depuis ce chemin, puisqu'un stock initial ne peut plus être déclaré après des mouvements (voir § 6).

### 2.5 Décisions H2 respectées

Aucun réalignement automatique, aucune réécriture de l'historique, aucune modification silencieuse. Les écarts sont conservés jusqu'à un inventaire et les stocks initiaux négatifs existants ne sont pas modifiés automatiquement. Les tests 8 et 10 vérifient ces trois derniers points.

## 3. Fichiers modifiés

| Fichier | Nature |
|---|---|
| `app/Http/Controllers/ArticleController.php` | `store` : refus de `stock_disponible`, création à 0. `update` : branche « Stock » déplacée dans `parametrerStock()` (validation, transaction, verrou, règles 1 à 3) et refus d'un `stock_disponible` injecté dans la branche classique. Ajout de `stockDisponibleModifie()`, de 3 constantes de message et d'un `withCount('mouvements')` dans `index`. |
| `resources/views/articles/index.blade.php` | Stock disponible en lecture seule, non transmis, avec texte d'aide. Attribut `data-mouvements` et stock initial verrouillé à l'affichage (avec la raison) quand le serveur le refuserait. |
| `tests/Feature/Stock/ParametrageStockH2bTest.php` | **Nouveau** : 12 tests (les 10 cas obligatoires, l'interface et l'autorisation). |
| `tests/Feature/Etats/CoutStockInitialTest.php` | `test_stock_initial_declare_apres_des_mouvements_fige_au_prix_declare` devient `…_est_refuse` (changement de règle, voir § 6). |
| `tests/Feature/Inventaire/InventaireValidationTest.php` | L'écrasement de la projection après comptage est simulé directement en base, puisque le paramétrage le refuse désormais. Le contrôle de l'inventaire testé reste identique. |
| `tests/Feature/Evolution/AnomaliesFinalesTest.php` | La requête « prix effacé par la fenêtre Stock » reproduit désormais l'écran : stock initial enregistré renvoyé, stock disponible non transmis. Auparavant, elle envoyait un stock initial divergent, que H2b refuse à juste titre. |
| `docs/RAPPORT_H2B_SECURISATION_PARAMETRAGE_STOCK.md` | Le présent rapport. |

**Non modifiés :**
- `app/Models/Article.php` (protections générales du modèle) ;
- les migrations et la base ;
- les opérations de réception, de livraison, de mise au rebut, d'inventaire et de régularisation ;
- `App\Stock\CoutStockInitial`.

Aucun déclencheur SQL ajouté et aucune classe `App\Stock\RegistreStock` créée.

## 4. Protections mises en place

| Menace | Protection |
|---|---|
| Requête HTTP directe vers `POST /articles` avec `stock_disponible` | Refus explicite sur le serveur (test 2 : 500, −3, « abc ») ; écriture forcée à 0. |
| Requête directe ou champ injecté vers `PUT /articles/{id}`, fenêtre « Stock » | Refus explicite si la valeur diffère ; jamais écrit depuis la requête (tests 4 et 10). |
| Champ `stock_disponible` injecté dans le formulaire de modification | Refus explicite si la valeur diffère, valeur non entière comprise (test 4) ; sans effet si elle est identique (test 5). |
| Modification du stock initial après mouvements ou sur un article incohérent | Refus explicite, avec orientation vers l'inventaire (tests 7, 8 et 10). |
| Mise à jour perdue lors d'une livraison ou d'une réception simultanée | `DB::transaction` (3 tentatives) et `lockForUpdate()` sur l'article : les contrôles (mouvements, divergence) et l'écriture voient le même état verrouillé. |
| Champs vides | Valeur actuelle conservée, sans erreur serveur (test 3). |
| Accès | Inchangé : capacité `gerer-stock` (test d'autorisation : Consultant → 403). |
| Messages d'erreur | Rattachés aux champs `stock_disponible` et `stock_initial`, en français, avec la voie de correction (inventaire ou régularisation tracée). |

**Appels Eloquent.** Les deux seuls chemins applicatifs qui écrivaient `stock_disponible` ou `stock_initial` à partir d'une saisie libre sont ceux traités ici. Les autres écritures recensées sont des traitements métier tracés, hors périmètre C-01 :
- réception (`CommandeController`) ;
- livraison (`DemandeController`) ;
- inventaire (`GestionInventaires`) ;
- régularisation tracée (`RegularisationStockInitial`).

`Article` garde `stock_disponible` et `stock_initial` dans `$fillable`. Une écriture Eloquent directe (`$article->update([...])`) reste donc techniquement possible depuis du code. Conformément à la consigne, **les protections générales du modèle ne sont pas modifiées** : elles relèvent de H2d.

## 5. Tests et résultats

### 5.1 Tests H2b (`tests/Feature/Stock/ParametrageStockH2bTest.php`)

| N° | Cas obligatoire | Test | Résultat |
|---|---|---|---|
| 1 | Création sans stock disponible | `test_1_creation_sans_stock_disponible` | Réussi |
| 2 | Création avec stock disponible frauduleux | `test_2_creation_avec_stock_disponible_frauduleux_refusee` | Réussi |
| 3 | Modification normale des autres paramètres | `test_3_modification_normale_du_prix_et_du_stock_de_securite` | Réussi |
| 4 | Stock disponible différent : refusé | `test_4_stock_disponible_different_refuse` | Réussi |
| 5 | Stock disponible identique : accepté | `test_5_stock_disponible_identique_accepte_sans_modification` | Réussi |
| 6 | Stock initial sans mouvement et sans divergence : autorisé | `test_6_stock_initial_sans_mouvement_ni_ecart_autorise` | Réussi |
| 7 | Refus si un mouvement existe (entrée, sortie, rebut) | `test_7_stock_initial_refuse_des_qu_un_mouvement_existe` | Réussi |
| 8 | Refus en cas de divergence | `test_8_stock_initial_refuse_en_cas_de_divergence` | Réussi |
| 9 | Aucun mouvement créé | `test_9_aucun_mouvement_cree` | Réussi |
| 10 | Aucun réalignement (écarts et stock initial négatif conservés) | `test_10_aucun_realignement_automatique` | Réussi |
| — | Interface : champ en lecture seule, non transmis, verrou signalé | `test_fenetre_stock_affiche_le_stock_disponible_en_lecture_seule` | Réussi |
| — | Autorisation inchangée | `test_sans_capacite_gerer_stock_parametrage_interdit` | Réussi |

Bilan : **12 tests sur 12 réussis**, sur MariaDB et sur MySQL 8.0.33.

### 5.2 Non-régression

| Campagne | Base | Résultat |
|---|---|---|
| Stock (dont H2a et H2b), États, Inventaire, Articles (lot E), Évolution, Consultant | `gestok_test` (MariaDB) | **310 / 310** réussis (3 959 assertions) |
| H2b, Articles (lot E), `CoutStockInitialTest`, `CorrectionsAuditGlobalTest`, `AnomaliesFinalesTest`, `InventaireValidationTest` | MySQL 8.0.33 jetable (port 3308, arrêtée ensuite) | **73 / 73** réussis (864 assertions) |
| Suite complète | `gestok_test` (MariaDB) | **1 091 / 1 093** réussis (8 874 assertions) ; 2 échecs historiques |

Les 2 échecs de la suite complète sont les échecs historiques connus, inchangés depuis `e8d3fd8` (kit Breeze d'origine) et sans lien avec H2b :
- `AuthenticationTest::test_users_can_logout` (redirection après déconnexion différente de `/`) ;
- `ExampleTest` (`GET /` renvoie 404).

Le paramétrage existant reste opérationnel : `CorrectionsAuditGlobalTest`, `LotECodificationArticlesTest`, `A2A3EtatsMouvementsTest` et le premier test de `CoutStockInitialTest` (modification du prix sur un article avec mouvements) passent sans modification.

### 5.3 Vérifications

- `git diff --check` : aucun défaut, nouveau fichier compris (vérifié avec `git add -N`, puis retrait de l'index).
- Tous les fichiers modifiés ont été relus.
- Aucune migration créée ni exécutée hors des bases de test. Aucune donnée réelle lue ni modifiée.

## 6. Difficultés et décisions restantes

1. **Fin du « paramétrage tardif » de R-03.** La règle R-03 permettait de déclarer un stock initial après des mouvements, avec un coût figé au prix déclaré. La règle 2 l'interdit désormais.
   - Le test correspondant de `CoutStockInitialTest` attend maintenant un refus, sans aucune écriture.
   - `CoutStockInitial::figerAuParametrage` reste appelé, mais il est devenu sans effet depuis ce chemin.
   - **Décision à confirmer :** l'unique voie de correction d'un stock d'ouverture oublié est l'inventaire (ajustement valorisé au CMUP courant), et non plus une déclaration de stock initial. Le nettoyage éventuel de `figerAuParametrage` pourra être examiné plus tard (H2d ou au-delà) ; il n'est pas fait ici.
2. **Projection qui suit le stock initial** (article sans mouvement et cohérent). Ce choix applique la recommandation validée du rapport H2 (§ 5.3) : sans lui, toute première saisie du stock initial créerait un écart. Ce n'est pas un réalignement, puisqu'aucune divergence n'existe avant l'écriture, et le test 8 vérifie qu'une divergence bloque la modification.
3. **Protection Eloquent générale.** Une écriture directe de `stock_disponible` par du code reste possible tant que H2d n'est pas réalisé. Aucun chemin applicatif ne le fait à partir d'une saisie libre (§ 4).
4. **Inventaire en cours.** Si le stock initial d'un article cohérent et sans mouvement est modifié pendant un inventaire où il est compté, la projection change. La validation de l'inventaire le détecte déjà et la bloque (« Le stock disponible a été modifié hors mouvement »). Le comportement est sûr ; aucune action n'est requise en H2b.
5. **`stock_initial` injecté à la création.** Il reste ignoré (forcé à 0) sans message, comme avant. Ce champ n'est pas visé par C-01 ; un refus explicite pourra être ajouté si vous le souhaitez.

Aucune dépendance technique n'a imposé d'anticiper H2c.

## 7. Confirmation : H2c n'est pas commencé

- La réception, la livraison, la mise au rebut et l'ajustement ne sont pas centralisés.
- Ni `App\Stock\RegistreStock` ni aucun déclencheur SQL n'ont été créés, et aucune migration n'a été ajoutée.
- Les gardes du modèle `Article` ne sont pas modifiées.
- H2c, H2d, H2e et H2f ne sont pas commencés.

## 8. Statut Git final

- Branche `feature/etats-stock-cmup`, HEAD = `7e771fb`, identique à `origin/feature/etats-stock-cmup`. `main` et `develop` ne sont pas touchées.
- Fichiers modifiés, non commités :
  - `app/Http/Controllers/ArticleController.php`
  - `resources/views/articles/index.blade.php`
  - `tests/Feature/Etats/CoutStockInitialTest.php`
  - `tests/Feature/Evolution/AnomaliesFinalesTest.php`
  - `tests/Feature/Inventaire/InventaireValidationTest.php`
- Fichiers nouveaux, non suivis :
  - `tests/Feature/Stock/ParametrageStockH2bTest.php`
  - `docs/RAPPORT_H2B_SECURISATION_PARAMETRAGE_STOCK.md`
- **Aucun commit, aucun push, aucun déploiement.** En attente de votre validation.

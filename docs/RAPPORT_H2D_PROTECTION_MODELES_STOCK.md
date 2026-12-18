# Rapport H2d : protection des modèles contre les écritures directes sur le stock

- **Branche :** `feature/etats-stock-cmup`.
- **HEAD de départ :** `2768ebb` (H2c-7), identique en local et sur `origin`.
- **Git :** aucun commit, aucun push, `main` et `develop` non touchées.
- **Bases :** `gestok_test` (MariaDB 10.11.14) et une instance MySQL 8.0.33 jetable (port 3308). Aucune base réelle.

## Synthèse

| Élément | Résultat |
|---|---|
| Protections mises en place | Constructeurs de requêtes Eloquent gardés pour `Article` et `MouvementStock`, gardes d'événements, autorisations à usage unique détenues par `RegistreStock` (quantités, mouvements) et `CoutStockInitial` (coût du stock initial) |
| Écritures Eloquent qui contournent le registre | **Toutes refusées** : `create`, `forceCreate`, `fill`, `forceFill`, `update`, `save`, `saveQuietly`, `updateQuietly`, `withoutEvents`, `increment`/`decrement`, opérations de masse, relations, `upsert`, `updateOrInsert`, `insert*`, `delete`, `forceDelete`, `destroy`, `truncate` |
| Opérations légitimes | **Inchangées** : création à stock nul, paramétrage et régularisation du stock initial, mise au rebut, réception, livraison, validation d'inventaire, gel et correction du coût du stock initial |
| Règles métier, droits, messages, CMUP, nombre de tentatives | Inchangés |
| Schéma, migrations, déclencheurs SQL | Inchangés (hors périmètre) |
| MariaDB, suite complète | **1 192 réussis** (1 175 de la référence H2c et 17 nouveaux), **2 échecs Breeze historiques** ; après D-4 et D-5 : **1 202 réussis**, 2 échecs Breeze (§ 13.7) |
| MySQL 8, suite complète | **1 187 réussis sur 1 194** ; 7 échecs, comme en H2c-7 (2 échecs Breeze et 5 garde-fous liés au nom de la base, qui réussissent sur `gestok_test`) ; après D-4 et D-5 : **1 197 réussis sur 1 204**, mêmes 7 échecs (§ 13.7) |
| Limites résiduelles | Constructeur de base (`DB::table`, `toBase()`, `getQuery()`), SQL brut, cascades SQL, réflexion PHP : renvoyés à H2e (§ 11) |

---

## 1. Objectif et périmètre

**Objectif.** Aucun code applicatif ne doit pouvoir modifier par Eloquent les données sensibles du stock en contournant `RegistreStock`, quelle que soit la méthode Eloquent employée.

**Dans le périmètre :**
- protections applicatives Laravel/Eloquent des modèles `Article` et `MouvementStock` ;
- les ajustements strictement nécessaires dans `RegistreStock` et `CoutStockInitial`, propriétaires des écritures autorisées.

**Hors périmètre (H2e) :**
- déclencheurs SQL et contraintes de base, migrations et schéma ;
- écritures par le constructeur de requêtes de base et par le SQL brut ;
- toute nouvelle fonctionnalité métier, toute reprise de la centralisation H2c.

## 2. État initial des protections

### 2.1 Modèle `Article` (avant H2d)

| Mécanisme | Effet réel |
|---|---|
| `$fillable` contient `stock_initial` et `stock_disponible` | Affectation de masse **autorisée** sur les deux quantités ; `cout_stock_initial*` non remplissables, mais `forceFill` et la fabrique, qui ignore la protection de remplissage, les écrivent |
| `saving` : `parametre_le` jamais effacé | Sans lien avec le stock |
| `saving` : coût figé (R-03) | Refus seulement **après le gel**, par le modèle, sauf si le drapeau statique `CoutStockInitial::correctionEnCours()` est levé (correction exceptionnelle, `try`/`finally`) |
| `saving` : stock initial négatif | Refuse un stock initial négatif, ou la modification d'un stock initial négatif existant, sauf si le drapeau `RegularisationStockInitial::enCours()` est levé. **Ce drapeau n'est plus jamais levé depuis H2c-6** |
| `stock_disponible` | **Aucune garde** |
| Constructeur de requêtes | **Aucune garde** : `Article::whereKey(…)->update([...])`, `increment`, `decrement` passent outre tous les événements |

### 2.2 Modèle `MouvementStock` (avant H2d)

| Mécanisme | Effet réel |
|---|---|
| `creating` : `CoutStockInitial::figerAuPremierMouvement` | Gel du coût au premier mouvement (à conserver) |
| `saving` : contrôles de sens et d'origine | Cohérence de l'origine et du sens (à conserver) |
| `updating` : origine immuable | Seuls `source_type`, `source_id` et `reference_source` déjà renseignés sont protégés, et seulement par les événements |
| Création | **Ouverte à tout appelant** (`create`, `forceCreate`, `new` + `save`, relation, `insert`) |
| Modification | Quantité, type, article, prix, date, motif, utilisateur, sens et ligne d'inventaire : **modifiables** |
| Suppression | **Aucune garde** (`delete`, `destroy`, masse, `truncate`) |

### 2.3 Autres protections existantes (constatées, non modifiées)
- **Déclencheurs SQL** (`App\Support\ProtectionsBase`, anomalie D) :
  - `mouvements_origine_immuable` : origine immuable en base ;
  - `demandes_interdire_suppression_si_mouvements`.
- **`RegistreStock` (H2c)** :
  - transaction exigée ;
  - verrous par identifiant croissant ;
  - relecture sous verrou ;
  - décrément conditionnel et comparaison-écriture.

  Ces règles valent seulement pour qui appelle le registre ; rien n'obligeait à l'appeler.
- **Test structurel H2c-7** : il détecte dans le **code source** les écritures hors registre. Il ne protège pas l'exécution.

### 2.4 Écritures légitimes recensées (points d'entrée)

| Écrivain | Écriture | Forme Eloquent |
|---|---|---|
| `RegistreStock::entrer` | `stock_disponible` +q | `Article::whereKey()->increment()` |
| `RegistreStock::decrementer` (sortie, rebut) | `stock_disponible` −q, conditionnel | `Article::whereKey()->where()->decrement()` |
| `RegistreStock::comparerEtEcrire` (inventaire) | `stock_disponible` | `Article::whereKey()->where()->update()` |
| `RegistreStock::definirStockInitial` | `stock_initial` et `stock_disponible` | `Article::whereKey()->where()->where()->update()` |
| `RegistreStock::regulariserStockInitialNegatif` | `stock_initial` | `Article::whereKey()->where()->update()` |
| `RegistreStock::creerArticle` | création à 0 / 0 | `Article::create()` |
| `RegistreStock::ecrireMouvement` | nouveau mouvement | `MouvementStock::create()` (crochets conservés) |
| `CoutStockInitial::figerAuPremierMouvement` | `cout_stock_initial*` | `Article::whereKey()->whereNull()->where()->update()`, appelé par le crochet `creating` d'un mouvement |
| `CoutStockInitial::figerAuParametrage` | `cout_stock_initial*` | `Article::whereKey()->whereNull()->update()` |
| `CoutStockInitial::corriger` | `cout_stock_initial*` | `$a->forceFill([...])->save()` |
| `ArticleController::update`, `parametrerStock`, `destroy` | prix, seuil, libellé, code, archivage | `$article->update([...])` sans colonne sensible |

**Aucun** chemin légitime ne modifie un mouvement existant, ne supprime un mouvement ni ne supprime un article. Les migrations écrivent par `DB::table` et ne sont donc pas concernées.

## 3. Vulnérabilités et contournements identifiés

| Réf. | Contournement (avant H2d) | Statut après H2d |
|---|---|---|
| V-01 | `Article::create`, `forceCreate`, fabrique ou `insert` avec une quantité non nulle | Refusé |
| V-02 | `$article->update`, `fill`, `forceFill`, `save` ou `push` sur `stock_disponible` (aucune garde) | Refusé |
| V-03 | `stock_initial` positif modifié par le modèle | Refusé |
| V-04 | `saveQuietly()`, `updateQuietly()` et `withoutEvents()` contournent toutes les gardes `saving`, y compris R-03 | Refusé (garde du constructeur de requêtes) |
| V-05 | Mises à jour en masse : `update`, `increment`, `decrement`, `incrementEach`, `decrementEach`, `upsert`, `updateOrInsert`, `insertUsing`, relations | Refusé |
| V-06 | Coût du stock initial : `forceFill` avant le gel, requête à tout moment (contourne R-03) | Refusé (seul `CoutStockInitial` écrit) |
| V-07 | Création directe d'un mouvement (`create`, `forceCreate`, `new` + `save`, relation, `insert*`, `firstOrCreate`) | Refusé, **sans effet de bord** (le gel du coût n'est pas exécuté) |
| V-08 | Modification d'un mouvement (quantité, type, article, prix, date, motif, utilisateur) | Refusé, quelle que soit la colonne |
| V-09 | Suppression d'un mouvement (`delete`, `forceDelete`, `destroy`, `deleteQuietly`, masse, `truncate`) | Refusé |
| V-10 | Suppression d'un article qui a des mouvements : la clé étrangère `ON DELETE CASCADE` efface son journal | Refusé |
| V-11 | Écritures par `DB::table`, `toBase()`, `getQuery()` ou le SQL brut | **Non couvert** (limite assumée, § 11) |
| V-12 | Cascades SQL : suppression d'une catégorie ou d'un type, d'où celle des articles puis des mouvements ; `mouvement_stocks.user_id ON DELETE SET NULL` | **Non couvert** (SQL, § 11). L'application archive les catégories et les types ; un compte porteur de mouvements n'est jamais supprimé (règle Q9) |

## 4. Architecture de la solution retenue

### 4.1 Point de passage commun : le constructeur de requêtes du modèle

Toute écriture Eloquent passe par le constructeur de requêtes du modèle (`Illuminate\Database\Eloquent\Builder`), y compris quand les événements sont désactivés :

| Opération | Méthode du constructeur appelée |
|---|---|
| `save()` d'un nouveau modèle | `insertGetId()` (`performInsert`) |
| `save()` d'un modèle existant | `update($dirty)` (`performUpdate`) |
| `saveQuietly()`, `updateQuietly()`, `withoutEvents()` | mêmes méthodes, sans événements |
| `delete()`, `forceDelete()`, `destroy()`, `deleteQuietly()` | `delete()` |
| `increment()` ou `decrement()` d'un modèle | `increment()` ou `decrement()` |
| requêtes de masse, relations (`$a->mouvements()->update()`) | méthode correspondante |

Les deux modèles déclarent donc un constructeur dédié (`newEloquentBuilder`) :
- `App\Stock\Protection\RequeteArticle` ;
- `App\Stock\Protection\RequeteMouvementStock`.

Chacun surcharge **toutes** les méthodes d'écriture, y compris celles que Laravel transmet sans les définir (`insert`, `insertGetId`, `insertOrIgnore`, `insertUsing`, `insertOrIgnoreUsing`, `incrementEach`, `decrementEach`, `updateOrInsert`, `truncate`). Chaque surcharge applique les règles de `App\Stock\Protection\GardeEcrituresStock`, puis appelle la méthode d'origine : le comportement des écritures autorisées est inchangé.

**Pourquoi pas `$fillable` ni `$guarded` ?**
- `forceFill`, la fabrique (sans protection de remplissage) et le constructeur de requêtes les ignorent ;
- `$fillable` n'a donc pas été modifié, ce qui évite toute régression d'affectation de masse.

### 4.2 Gardes d'événements, en complément

| Garde | Rôle |
|---|---|
| `Article::saving`, après les gardes existantes | Même règle, plus tôt ; les messages d'origine (stock initial négatif, coût figé) restent prioritaires |
| `MouvementStock::creating`, enregistrée **avant** le gel du coût | Une création refusée n'a aucun effet de bord |
| `MouvementStock::updating`, après la garde d'origine | Immutabilité (message d'origine conservé pour l'origine) |
| `MouvementStock::deleting` | Refus de la suppression |

### 4.3 Autorisations explicites, à usage unique

Pour distinguer une écriture légitime d'une écriture directe, H2d utilise une **autorisation explicite** (`App\Stock\Protection\AutorisationEcriture`). Ses propriétés :

| Propriété | Mise en œuvre |
|---|---|
| Explicite et ciblée | Une connexion, une table, une opération (mise à jour ou insertion), **un article** (`id = valeur` au premier niveau, conditions jointes par AND, sans jointure), et les **seules colonnes sensibles nommées** |
| À usage unique | Consommée par la garde au moment de l'écriture ; une seconde écriture est refusée |
| Limitée dans le temps | Ouverte juste avant UNE requête et refermée par `finally`, même en cas d'erreur ; une seule ouverte à la fois |
| Difficile à détourner | Ouverte par une méthode **privée** (`sousAutorisation`, trait `DetientUneAutorisationEcriture`) de son propriétaire. Chaque propriétaire a sa propre autorisation (propriété statique privée du trait). Les gardes n'interrogent **que** `RegistreStock` (quantités, mouvements) et `CoutStockInitial` (coût) : une autre classe qui utiliserait le trait n'obtiendrait aucun droit |
| Pas un indicateur global | Rien n'autorise « toutes les écritures suivantes ». Le verrou du registre ne donne lui-même aucun droit : une écriture directe dans une transaction où l'article est verrouillé reste refusée (test dédié) |

Une écriture de masse (sans article unique) n'est jamais couverte par une autorisation.

### 4.4 Fichiers de la solution

| Fichier | Rôle |
|---|---|
| `app/Stock/Protection/EcritureStockInterdite.php` | Exception (`LogicException`) : erreur de programmation, jamais un refus métier |
| `app/Stock/Protection/AutorisationEcriture.php` | Autorisation à usage unique |
| `app/Stock/Protection/DetientUneAutorisationEcriture.php` | Trait du propriétaire : ouverture privée, consultation, consommation |
| `app/Stock/Protection/GardeEcrituresStock.php` | Règles : colonnes sensibles, article visé, messages |
| `app/Stock/Protection/RequeteArticle.php` | Constructeur de requêtes gardé d'`Article` |
| `app/Stock/Protection/RequeteMouvementStock.php` | Constructeur de requêtes gardé de `MouvementStock` |

## 5. Protections apportées à `Article`

**Champs sensibles retenus :**
- quantités : `stock_initial`, `stock_disponible` ;
- valorisation du stock initial (R-03) : `cout_stock_initial`, `cout_stock_initial_fige_le`.

**Non protégés**, faute de lien avec les écritures de stock : `prix_unitaire`, `stock_securite`, `libelle`, `code`, `categorie_id`, `type_article_id`, `archiver`, `parametre_le` (ce dernier a sa propre garde existante).

| Opération | Comportement H2d |
|---|---|
| `Article::create`, `forceCreate`, `new` + `save`, `saveQuietly`, `insert`, `insertGetId`, `insertOrIgnore`, `firstOrCreate`, fabrique | Autorisé si les quantités sont absentes ou nulles et le coût absent ; sinon refusé |
| `$a->stock_disponible = …; save()`, `fill()`, `forceFill()`, `update()`, `push()`, `updateOrCreate()` | Refusé dès qu'une quantité ou un coût change (seul `CoutStockInitial` écrit le coût) |
| `saveQuietly()`, `updateQuietly()`, `withoutEvents()` | Refusé (garde du constructeur de requêtes) |
| `$a->increment()` ou `decrement()` sur une quantité | Refusé |
| `Article::where(…)->update()`, `increment`, `decrement`, `incrementEach`, `decrementEach` sur une quantité ou le coût, y compris en nom qualifié, entre guillemets obliques, en expression brute ou en colonne « extra » | Refusé, sauf autorisation du propriétaire pour cet article et ces colonnes |
| `upsert`, `updateOrInsert`, `insertUsing`, `insertOrIgnoreUsing` avec une colonne sensible | Refusé |
| `$mouvement->article()->update([...])` | Refusé |
| Colonnes non sensibles (prix, seuil, libellé…), unitairement ou en masse | **Autorisé**, comme avant |
| `delete`, `destroy`, `forceDelete`, `deleteQuietly` d'un article qui a des mouvements | Refusé ; sans mouvement : comportement ordinaire |
| `Article::truncate()` | Refusé |

## 6. Protections apportées à `MouvementStock`

**Champs immuables : tous.** Cela couvre `article_id`, `user_id`, `type`, `quantite`, `prix_unitaire`, `motif`, `date_mouvement`, `source_type`, `source_id`, `reference_source`, `sens`, `inventaire_ligne_id` et les horodatages. Un mouvement enregistré n'est jamais modifié : une correction passe par une nouvelle opération de stock tracée (inventaire).

| Opération | Comportement H2d |
|---|---|
| `create`, `forceCreate`, `new` + `save` ou `saveQuietly`, `withoutEvents(create)`, `$article->mouvements()->create()`, `firstOrCreate` | Refusé hors autorisation `RegistreStock` ; **aucun gel du coût** n'est exécuté |
| `insert`, `insertOrIgnore`, `insertUsing`, `insertOrIgnoreUsing` | Refusé dans tous les cas (le registre n'utilise que `create`, donc `insertGetId`) |
| `fill`, `forceFill`, `update`, affectation puis `save`, `saveQuietly`, `updateQuietly`, `increment`, `touch`, `updateOrCreate` | Refusé |
| Masse : `update`, `increment`, `decrement`, `incrementEach`, `decrementEach`, `touch`, `upsert`, `updateOrInsert`, relation `update` | Refusé |
| `delete`, `forceDelete`, `deleteQuietly`, `destroy`, masse, relation `delete`, `truncate` | Refusé |
| Création par `RegistreStock::ecrireMouvement` (entrée, sortie, rebut, ajustement) | Autorisé : une ligne, pour l'article de l'opération, autorisation consommée à l'insertion |

**Ordre des événements :**
1. `saving` : contrôles d'intégrité (sens, origine), messages conservés ;
2. `creating` : garde H2d ;
3. `creating` : gel du coût ;
4. insertion (garde du constructeur de requêtes, consommation de l'autorisation).

## 7. Compatibilité avec `RegistreStock`

**Modifications de `RegistreStock`** : aucune réécriture.
- Les 5 écritures d'article (`entrer`, `decrementer`, `comparerEtEcrire`, `definirStockInitial`, `regulariserStockInitialNegatif`) sont **enveloppées** par `ecrireArticle(article, colonnes, écriture)`.
- La création du mouvement est enveloppée de la même façon dans `ecrireMouvement`.
- Requêtes, conditions, verrous, ordre, contrôles, exceptions et valeurs de retour : identiques.
- `creerArticle` est inchangé : la création à 0 / 0 est autorisée par la règle d'insertion.

**Modifications de `CoutStockInitial` :**
- les 3 écritures (`figerAuPremierMouvement`, `figerAuParametrage`, `corriger`) sont enveloppées de la même façon ;
- l'ancien drapeau `correctionEnCours` a été remplacé par l'autorisation de nature « correction » (D-5, § 13) ; la garde R-03 du modèle et son message sont inchangés.

**Garanties inchangées :**
- calcul du CMUP (`App\Etats\Valorisation`) : non modifié ;
- inventaires, réception, livraison : règles non modifiées ;
- tentatives : 3 en réception et en régularisation, comme en H2c ;
- droits, messages, redirections : non modifiés.

**Crochets :** le gel du coût au premier mouvement et les contrôles d'origine et de sens fonctionnent sous le registre, ce que démontrent les tests du § 8.

**`RegularisationStockInitial::enCours` :** plus levé depuis H2c-6, il a été supprimé après démonstration (D-4, § 13).

## 8. Matrice des tests réalisés

Nouveau fichier : `tests/Feature/Stock/H2dProtectionModelesStockTest.php` (17 tests).

**Méthode de vérification :**
- chaque refus doit être levé par `EcritureStockInterdite` (et non par une autre erreur) ;
- la ligne relue en base doit être **identique** avant et après la tentative.

| Matrice | Cas | Test | Résultat |
|---|---|---|---|
| Article 1 | Création à stock nul (Eloquent, sans stock, `RegistreStock::creerArticle`) | `test_article_1_creation_a_stock_nul_autorisee` | Autorisée, 0 / 0 en base |
| Article 2 | Création avec quantité ou coût injecté (13 voies) | `test_article_2_creation_avec_stock_injecte_refusee` | Refusée, 0 article en base |
| Article 3 à 8 | Affectation + `save`, `fill`, `forceFill`, `update`, `saveQuietly`, `updateQuietly`, `withoutEvents`, `increment`, `decrement`, `updateOrCreate`, `push` | `test_article_3_a_8_modification_par_le_modele_refusee` | Refusées, ligne inchangée |
| Article 9 | Masse : `update`, nom qualifié, nom entre guillemets obliques, `increment`, `decrement`, expression brute, colonne « extra », `incrementEach`, `decrementEach`, `upsert`, `updateOrInsert`, `insertUsing`, coût, relation | `test_article_9_mises_a_jour_en_masse_refusees` | Refusées, lignes inchangées ; colonnes non sensibles toujours modifiables |
| Article (coût) | Coût du stock initial avant et après le gel ; gel légitime ; correction exceptionnelle | `test_cout_du_stock_initial_protege_avant_et_apres_le_gel` | Conforme |
| Article (suppression) | Suppression d'un article qui a des mouvements (6 voies) ; article sans mouvement | `test_suppression_d_article_avec_mouvements_refusee` | Journal intact |
| Article 10 | Paramétrage du stock initial par l'écran | `test_article_10_parametrage_legitime_du_stock_initial` | 40 / 40, message inchangé, aucun mouvement |
| Article 11 | Régularisation par l'écran | `test_article_11_regularisation_legitime_du_stock_initial` | −5 → 3, disponible 4 inchangé, journal |
| Article 12 et Mouvement 4 | `rebuter`, `definirStockInitial`, `regulariserStockInitialNegatif` par le registre ; aucune autorisation résiduelle | `test_article_12_et_mouvement_4_ecritures_legitimes_du_registre` | Conformes ; écriture directe ultérieure refusée |
| Autorisation | Le verrou du registre ne donne aucun droit | `test_verrou_du_registre_sans_effet_sur_une_ecriture_directe` | Refusée |
| Autorisation | Usage unique, ciblage, méthode d'ouverture privée, aucune autorisation hors écriture | `test_autorisation_a_usage_unique_et_ciblee` | Conforme |
| Mouvement 1 à 3 | `create`, `forceCreate`, `new` + `save`, `saveQuietly`, `withoutEvents`, relation, `insert`, `insertGetId`, `insertOrIgnore`, `insertUsing`, `firstOrCreate` | `test_mouvement_1_a_3_creation_directe_refusee_sans_effet_de_bord` | Refusées, aucun mouvement, coût non figé |
| Mouvement 5 à 9 | `fill`, `forceFill`, `update`, affectation + `save`, `saveQuietly`, `updateQuietly`, `increment`, `touch`, `updateOrCreate` | `test_mouvement_5_a_9_modification_par_le_modele_refusee` | Refusées, mouvement inchangé |
| Mouvement 10 | Masse : `update`, `increment`, `decrement`, `incrementEach`, `decrementEach`, `touch`, `upsert`, `updateOrInsert`, relation | `test_mouvement_10_mises_a_jour_en_masse_refusees` | Refusées |
| Mouvement 11 à 13 | `delete`, `forceDelete`, `deleteQuietly`, `destroy`, masse, relation, `truncate` | `test_mouvement_11_a_13_suppression_refusee` | Refusées, journal intact |
| Intégration | Mise au rebut et refus du paramétrage par les écrans | `test_integration_chemins_ecran_inchanges` | Conforme, messages inchangés |
| Limite | `toBase()->update()` et `DB::table()->update()` non couverts | `test_limite_residuelle_le_constructeur_de_base_n_est_pas_couvert_par_h2d` | Documente la limite H2e ; à inverser en H2e |

**Intégration couverte par les suites existantes**, rejouées avec les protections actives et toutes réussies :

| Opération | Suites de tests |
|---|---|
| Mise au rebut | `H2c0ReferenceEcrituresTest`, tests de la mise au rebut |
| Réception | `H2c0ReferenceEcrituresTest`, `CommandesTest`, `ReceptionCommandeConcurrenceTest` |
| Livraison | `LivraisonDemandeTest`, `LivraisonConcurrenceTest`, `LignesDemandeConcurrenceTest` |
| Validation des inventaires | `H2c5ValidationInventaireTest`, `H2c5ValidationInventaireTransactionsTest`, `InventaireValidationTest` |
| Stock initial | `H2c6StockInitialTest`, `H2c6StockInitialTransactionsTest`, `ParametrageStockH2bTest` |
| Coût du stock initial | `CoutStockInitialTest` |
| Concurrence | `H2c0ConcurrenceTest` et les autres tests en second processus |
| Structure | `H2c7EcrituresHorsRegistreTest` (aucune écriture hors registre dans le code source) |

### 8.1 Adaptation des jeux d'essai existants

Les gardes refusent désormais les jeux d'essai qui écrivaient le stock directement :
- `Article::create([... 'stock_disponible' => 50])` ;
- `MouvementStock::create(...)` pour un historique ;
- `forceFill(['stock_disponible' => 12])->saveQuietly()` pour un écart historique.

La première campagne avec les protections a donné **534 échecs** : 532 venaient exclusivement de ces jeux d'essai, auxquels s'ajoutent les 2 échecs Breeze. C'est la démonstration que les gardes agissent.

**Solution retenue : `tests/Support/EtatStockHistorique.php`, réservé aux tests.**
- Il pose un **état de départ** : données antérieures au registre, écart historique, stock initial négatif ancien, ancien mouvement sans origine.
- Il écrit par le constructeur de requêtes de base (`DB::table`), voie hors périmètre H2d et documentée (§ 11).
- **Aucun contournement n'est ajouté au code de l'application.** L'opération testée continue de passer par ses chemins réels.
- Il renvoie le modèle que renvoyait l'écriture Eloquent d'origine : mêmes attributs, état propre, même gel du coût au premier mouvement.

**Ampleur de l'adaptation :**
- 44 fichiers de tests modifiés ;
- 119 lignes de substitution strictement mécanique, vérifiées par script : appel d'origine ↔ appel de l'outil, plus l'import ;
- 22 écritures d'écart historique en cours de test converties en `EtatStockHistorique::poser`, `ecrire` ou `deplacerDisponible`, avec les mêmes valeurs.

**3 tests renforcés** (ils auraient réussi pour une mauvaise raison, le refus H2d étant aussi une `LogicException`) :
- `InventaireNonRegressionTest::test_sens_reserve_aux_ajustements` : message « Sens de mouvement invalide » exigé ;
- `InventaireNonRegressionTest::test_origine_inventaire_exige_un_inventaire_existant` : message « Origine de mouvement invalide » exigé ;
- `CorrectifsFinauxTest` : les refus d'intégrité ne doivent pas être des refus H2d, et le message d'immutabilité de l'origine est exigé.

`InventaireValidationTest`, contrôle de la contrainte unique « un mouvement par ligne » : le doublon est désormais inséré par l'outil, et la contrainte SQL le refuse toujours (`QueryException`).

## 9. Résultats MariaDB et MySQL 8

### 9.1 MariaDB 10.11.14 (`gestok_test`)

| Campagne | Résultat |
|---|---|
| Tests H2d (17) | 17 réussis |
| Suite complète (`php artisan test`) | **1 194 tests : 1 192 réussis, 2 échecs** |
| Référence H2c-7 | 1 177 tests : 1 175 réussis, 2 échecs |
| Différence | **+17 tests (H2d), +17 réussis, 0 nouvel échec** |

**Échecs (2), historiques Breeze et non liés à H2d :**
- `Tests\Feature\Auth\AuthenticationTest::test_users_can_logout` ;
- `Tests\Feature\ExampleTest::test_the_application_returns_a_successful_response` (`GET /` renvoie 404).

### 9.2 MySQL 8.0.33 (instance jetable)

| Campagne | Résultat |
|---|---|
| Tests H2d (17) | 17 réussis (170 assertions) |
| Campagne ciblée Stock, Inventaire, États (`phpunit -c phpunit-mysql8.xml`) | **273 tests, 273 réussis** |
| Suite complète (`phpunit -c phpunit-mysql8.xml tests`, base `gestok_h2a_test`) | **1 194 tests : 1 187 réussis, 7 échecs, 1 avertissement PHPUnit** |
| Référence H2c-7 (même commande) | 1 177 tests : 1 170 réussis, 7 échecs, 1 avertissement |
| Différence | **+17 tests, +17 réussis ; liste des échecs identique à H2c-7** (comparaison par script) |
| Rejeu des 5 échecs liés au nom de base (`phpunit-mysql8-gestok_test.xml`, base `gestok_test`) | **5 réussis** |

Les 7 échecs se décomposent comme suit, aucun n'étant lié à H2d :

| Nombre | Tests | Cause |
|---|---|---|
| 2 | `AuthenticationTest::test_users_can_logout`, `ExampleTest` | Échecs Breeze historiques |
| 5 | `CorrectifsFinauxTransactionsTest` (3 tests), `Lot3NumerotationConcurrenceTest::test_34_…`, `SchemaBaseDeTestTest::test_les_tests_ciblent_la_base_isolee` | Garde-fous qui exigent une base nommée `gestok_test` ; ils réussissent sur une telle base |

L'avertissement PHPUnit existait déjà : `Tests\Support\GardeBaseDeTest` n'étend pas `TestCase`.

**Comparaison avec la référence H2c, sur les deux moteurs :** aucun nouvel échec ; les 17 tests ajoutés réussissent.

## 10. Régressions éventuelles

**Aucune régression fonctionnelle constatée** : tous les chemins de GESTOK réussissent, sur les deux moteurs.

**Changements de comportement voulus, réservés au code qui contourne le registre :**
- une écriture Eloquent d'une quantité, du coût du stock initial ou d'un mouvement, auparavant acceptée, lève désormais `EcritureStockInterdite` ;
- la suppression Eloquent d'un article qui a des mouvements est refusée.

Aucun chemin applicatif n'en dépendait (cartographie du § 2.4, suites complètes).

**Messages existants conservés et prioritaires :**
- stock initial négatif ;
- coût figé ;
- origine immuable ;
- contrôles de sens et d'origine.

**Performance :** un contrôle en mémoire par écriture. La suppression d'un article exécute en plus une lecture (présence de mouvements).

## 11. Limites résiduelles (non couvertes par H2d)

1. **Constructeur de requêtes de base et SQL brut.** Les gardes ne s'appliquent pas à :
   - `DB::table('articles' | 'mouvement_stocks')` ;
   - `Model::query()->toBase()`, `->getQuery()`, `$model->getConnection()->table(...)` ;
   - `DB::statement`, `DB::update`, `DB::insert`, `DB::delete`, `DB::unprepared`.

   C'est délibéré, et le test « limite résiduelle » le démontre. Le test structurel H2c-7 détecte ces écritures dans le code source de l'application, mais n'empêche rien à l'exécution.
2. **Cascades SQL.**
   - La suppression d'une catégorie ou d'un type d'article (`cascadeOnDelete`) supprime les articles, puis leurs mouvements (`mouvement_stocks.article_id ON DELETE CASCADE`), sans passer par Eloquent `Article`. L'application archive les catégories et les types ; aucun écran ne les supprime.
   - `mouvement_stocks.user_id ON DELETE SET NULL` modifie un mouvement à la suppression d'un compte. La règle Q9 interdit de supprimer un compte porteur de mouvements.
3. **Réflexion PHP.** `ReflectionProperty`, `Closure::bind` ou `Closure::call` peuvent ouvrir une autorisation privée. Aucune protection écrite en PHP n'y résiste ; seule une garantie côté base de données couvre ce cas.
4. **Outils extérieurs à l'application :** client SQL, imports directs, autres applications sur la même base.
5. **Autre connexion de base** déclarée sur les modèles : non utilisée par GESTOK. Les autorisations portent le nom de la connexion.

## 12. Recommandations pour H2e

1. **Déclencheurs SQL**, dans le prolongement de `ProtectionsBase` :
   - `BEFORE UPDATE` et `BEFORE DELETE` sur `mouvement_stocks` : journal immuable, sauf une éventuelle procédure d'administration tracée ;
   - garde sur `articles.stock_initial`, `stock_disponible` et `cout_stock_initial*`.

   Pour le second point, l'autorisation est à étudier : variable de session positionnée par le registre dans sa transaction, ou procédures stockées. Coûts à évaluer : privilèges `TRIGGER` et `SUPER`, `log_bin_trust_function_creators`, comportement de MySQL 8 et de MariaDB.
2. **Clés étrangères :** passer `mouvement_stocks.article_id` en `RESTRICT`, et étudier les cascades `articles.categorie_id` et `type_article_id`. Cela suppose une migration, interdite en H2d.
3. **Privilèges du compte applicatif :** retirer `DELETE` sur `mouvement_stocks` et `TRUNCATE` si l'exploitation le permet.
4. **Test structurel élargi** (dans le prolongement de H2c-7) : interdire dans `app/` toute écriture sur `articles` ou `mouvement_stocks` par `DB::table`, `toBase()` ou `getQuery()`, hors liste blanche.
5. **Inverser le test « limite résiduelle »** quand une garantie SQL existera.

## 13. Traitement des points D-4 et D-5

Intervention limitée aux deux anciens drapeaux. D-1, D-2, D-3 et D-6 sont validés et n'ont pas été modifiés. HEAD inchangé (`2768ebb`), aucun commit ni push. Les modifications H2d initiales sont préservées : leurs empreintes ont été relevées avant l'intervention (§ 13.5).

### 13.1 Analyse de D-4 : `RegularisationStockInitial::enCours`

**Fonctionnement historique.**
- Le drapeau a été introduit au commit `3b24d41` (corrections d'audit du stock initial négatif).
- `regulariser()` le levait autour de `$a->forceFill(['stock_initial' => …])->save()`, dans un `try`/`finally`. Il levait ainsi la garde `Article::saving` « stock initial négatif », qui aurait sinon refusé de corriger un stock initial négatif existant.

**Depuis H2c-6** (`99e8302`), la régularisation écrit par `RegistreStock::regulariserStockInitialNegatif`, par une requête conditionnelle qui ne déclenche pas les événements du modèle. Plus aucune ligne ne positionne le drapeau : `git log -S 'self::$enCours = true'` montre l'ajout en `3b24d41` et la disparition en `99e8302`.

**Références relevées** avec `grep` dans `app`, `tests`, `routes`, `database`, `bootstrap`, `config` et `resources` :
- la déclaration et l'accesseur (`RegularisationStockInitial`) ;
- un seul lecteur, la garde `Article::saving` (`isDirty('stock_initial') && ! enCours()`).

Les autres occurrences de `enCours` sont des variables locales sans rapport (`ActionsDemande`, `TableauxDeBord\Espaces\Demandeur`, visionneuse PDF). Aucun test, événement, observateur (il n'en existe pas) ni service ne s'appuie sur le drapeau ; seuls des rapports antérieurs le citent.

**Rôle restant : aucun.**
- La propriété était privée, sans aucun positionnement : `! enCours()` valait toujours vrai. La condition était donc sans effet.
- La protection effective repose sur la garde H2d : constructeur de requêtes et `GardeEcrituresStock::enregistrementArticle`, qui refusent toute écriture du stock initial par le modèle. Elle s'ajoute aux messages d'origine sur le stock initial négatif, qui restent prioritaires.
- La seule écriture légitime passe par l'autorisation à usage unique de `RegistreStock`.

**Risque de la suppression : nul.** Comportement identique, car la condition retirée valait toujours vrai. La suppression retire même une exemption théorique (accessible seulement par réflexion).

### 13.2 Décision D-4

**Supprimé :**
- `RegularisationStockInitial::$enCours` et `enCours()` ;
- la condition `&& ! RegularisationStockInitial::enCours()` dans `Article::saving` (commentaire explicatif ajouté).

**Conservés à l'identique :**
- les règles de régularisation : permission `corriger-cout-stock-initial`, motif d'au moins 10 caractères, nouvelle valeur ≥ 0, refus si le stock initial n'est pas négatif, stock disponible inchangé (P-D5), journal ;
- les messages ;
- les 3 tentatives (`DB::transaction(…, 3)`).

### 13.3 Analyse de D-5 : `CoutStockInitial::correctionEnCours`

**Rôle historique (R-03).** Un booléen statique privé, levé par `corriger()` autour de `forceFill([...])->save()` (`try`/`finally`). Il levait la garde `Article::saving` qui refuse de modifier un coût **déjà figé**, avec le message « Le coût du stock initial est figé : seule une correction exceptionnelle peut le modifier. ».

**Comparaison des deux mécanismes :**

| Critère | `correctionEnCours` (ancien) | Autorisation à usage unique (H2d) |
|---|---|---|
| Portée | **Tout article**, toute écriture du coût par le modèle pendant la correction | **Un article**, les colonnes de coût, une seule écriture |
| Couverture | Événement `saving` seulement (contourné par `saveQuietly` ou une requête) | Événement **et** constructeur de requêtes |
| Durée | `try`/`finally` | `try`/`finally`, consommée à l'écriture, une seule ouverte à la fois |
| Ouverture | Propriété privée, `corriger()` seul | Méthode privée, `corriger()`, `figerAuPremierMouvement()`, `figerAuParametrage()` |
| Distinction gel / correction | Sans objet | **Absente avant D-5** : une autorisation de gel aurait été vue comme une correction par la garde R-03 |

**Coexistence avant D-5 : double protection inutile.** Le drapeau ne servait qu'à la garde R-03, alors que l'autorisation couvrait déjà la même écriture, de façon plus étroite. En théorie, le drapeau élargissait même les droits : pendant une correction, n'importe quel article pouvait passer la garde R-03 du modèle. La garde H2d du constructeur de requêtes bloquait toutefois cette écriture en pratique.

**Opérations vérifiées :**
- **Correction :** permission, motif, coût ≥ 0, journal `CorrectionCoutStockInitial`, transaction : inchangés.
- **Gel au premier mouvement et gel au paramétrage :** écrits par requête conditionnelle `whereNull('cout_stock_initial_fige_le')`, sans passer par le modèle ; ils ne peuvent pas modifier un coût figé.
- **Messages :** le message R-03 est inchangé, levé par le modèle avant la garde H2d.
- **Événements de `Article` :** la garde R-03, puis la garde du stock initial négatif, puis la garde H2d.
- **Autorisations multiples ou imbriquées :** une seule autorisation par propriétaire à la fois (refus explicite sinon) ; les autorisations de `CoutStockInitial` et de `RegistreStock` sont distinctes (gel du coût à l'intérieur de la création d'un mouvement).
- **Erreur en cours de transaction :** l'autorisation est refermée par `finally` et la transaction de l'appelant est annulée (journal compris).

### 13.4 Décision D-5 : unification explicite

**Supprimés :** `CoutStockInitial::$correctionEnCours` et `correctionEnCours()`.

**Nature explicite des autorisations de coût :**

| Nature | Ouverte par |
|---|---|
| `AUTORISATION_GEL` | `figerAuPremierMouvement`, `figerAuParametrage` |
| `AUTORISATION_CORRECTION` | `corriger` |

`AutorisationEcriture` reçoit une **nature facultative** ; `permet()` l'exige quand la garde la nomme. Les autorisations du registre n'ont pas de nature et ne changent pas.

**Nouvelle méthode `CoutStockInitial::correctionAutorisee(Article $article)`.** Elle est vraie seulement si une autorisation de nature **correction** est ouverte pour **cet article**, et pour les colonnes de coût modifiées. Elle est utilisée par :
- la garde R-03 de `Article::saving`, à la place de `correctionEnCours()` ;
- la garde H2d du modèle (`GardeEcrituresStock::enregistrementArticle`) pour le coût : par le modèle, seule une correction écrit le coût.

**Le constructeur de requêtes est inchangé :** il accepte toute autorisation de `CoutStockInitial` (le gel écrit par requête).

**Effets :**
- **Droits d'écriture : réduits, jamais élargis.** On passe de « tout article pendant une correction » à « cet article, ces colonnes, une fois ». Une autorisation de gel ne vaut jamais correction.
- **Restrictions propres à la correction conservées :** permission, motif, journal, transaction.
- **Gel du coût et messages d'origine** conservés.
- **Fermeture garantie** après succès comme après exception (`finally` du trait), vérifiée par les tests.

### 13.5 Modifications effectuées

| Fichier | D-4 / D-5 |
|---|---|
| `app/Stock/RegularisationStockInitial.php` | D-4 : drapeau et accesseur supprimés (13 lignes) |
| `app/Models/Article.php` | D-4 : condition `enCours()` retirée ; D-5 : `correctionEnCours()` remplacé par `CoutStockInitial::correctionAutorisee($article)` ; commentaires |
| `app/Stock/CoutStockInitial.php` | D-5 : drapeau supprimé, natures `gel` et `correction`, `correctionAutorisee()`, `autorisationCout($id, $nature)` ; `corriger()` sans `try`/`finally` de drapeau |
| `app/Stock/Protection/AutorisationEcriture.php` | D-5 : nature facultative (`__construct`, `permet`) |
| `app/Stock/Protection/DetientUneAutorisationEcriture.php` | D-5 : `autorisationOuverte(…, ?string $nature)` |
| `app/Stock/Protection/GardeEcrituresStock.php` | D-5 : le coût par le modèle exige `correctionAutorisee()` |
| `tests/Feature/Stock/H2dAnciensMecanismesTest.php` | Nouveau : 10 tests D-4 et D-5 en transactions réelles |
| `docs/RAPPORT_H2D_PROTECTION_MODELES_STOCK.md` | §§ 7, 13, décisions, fichiers |

**Préservation de H2d.** Avant l'intervention, les empreintes des 58 fichiers H2d (modifiés et non suivis) et le diff complet ont été enregistrés hors dépôt. Après l'intervention, seuls les fichiers listés ci-dessus diffèrent ; les 44 fichiers de jeux d'essai, les deux constructeurs de requêtes, `RegistreStock`, `MouvementStock`, `EtatStockHistorique` et `H2dProtectionModelesStockTest` sont identiques. Aucune commande `reset`, `clean`, `restore`, `checkout`, `rebase` ni `merge` n'a été utilisée.

### 13.6 Tests exécutés

**Nouveau fichier `H2dAnciensMecanismesTest`** (10 tests, `DatabaseMigrations`, transactions réelles) :

| Point | Test | Vérification (données relues en base) |
|---|---|---|
| D-4 | `test_d4_le_drapeau_n_existe_plus` | Ni méthode ni propriété `enCours` |
| D-4 | `test_d4_regularisation_normale` | −5 → 3, stock disponible 4 inchangé, journal complet, aucune autorisation ouverte |
| D-4 | `test_d4_regularisation_non_autorisee_et_ecriture_directe_refusees` | 403 et `AuthorizationException` sans la permission ; écritures directes refusées (message d'origine, puis H2d) ; base inchangée, aucun journal |
| D-4 | `test_d4_nouvelle_regularisation_apres_une_premiere_reussie_refusee` | Message « n'est pas négatif », valeur 3 conservée, un seul journal |
| D-4 | `test_d4_echec_pendant_l_ecriture_autorisation_refermee_et_rien_n_est_ecrit` | Panne juste après la requête autorisée du registre, puis panne au journal : transaction annulée, autorisation refermée, écriture directe ensuite refusée, régularisation suivante normale |
| D-4 | `test_d4_trois_tentatives_apres_interblocage_transitoire_puis_persistant` | Deux interblocages puis succès à la 3e tentative ; interblocage persistant : 3 tentatives puis échec sans écriture ; aucune autorisation ouverte |
| D-5 | `test_d5_le_drapeau_n_existe_plus_et_la_nature_est_exigee` | Ni méthode ni propriété `correctionEnCours` ; une autorisation de gel ne vaut pas correction ; ciblage par article et par colonne |
| D-5 | `test_d5_gel_au_premier_mouvement_puis_modifications_directes_refusees` | Avant le gel : affectation et `forceFill` refusés (H2d). Gel au premier mouvement, une seule fois. Après le gel : message R-03 d'origine (affectation, `forceFill`), H2d (`saveQuietly`, masse) ; coût inchangé |
| D-5 | `test_d5_correction_legitime_apres_gel_et_tentative_non_autorisee` | Sans permission : refus, aucun journal. Correction légitime : coût 2 000, date de gel conservée, journal. Autorisation refermée, écriture ordinaire suivante refusée |
| D-5 | `test_d5_autorisation_refermee_apres_une_exception_pendant_la_correction` | Panne pendant l'enregistrement autorisé : coût et journal annulés, autorisation refermée, correction suivante aboutie |

**Campagne ciblée de régression** (MariaDB) : 72 tests, **72 réussis**.
- `H2dAnciensMecanismesTest` et `H2dProtectionModelesStockTest` (les 17 tests de protection) ;
- `CoutStockInitialTest` (valorisation et coût) ;
- `H2c6StockInitialTest` et `H2c6StockInitialTransactionsTest` (stock initial) ;
- `RegistreStockTest` et `RegistreStockTransactionsTest` ;
- `H2c7EcrituresHorsRegistreTest`.

Réception, livraison, mise au rebut, inventaires, valorisation et CMUP sont couverts par les suites complètes ci-dessous.

### 13.7 Résultats MariaDB et MySQL 8

| Moteur | Campagne | Résultat | Référence H2d | Différence |
|---|---|---|---|---|
| MariaDB 10.11.14 | Suite complète (`php artisan test`) | **1 204 tests : 1 202 réussis, 2 échecs** | 1 194 : 1 192 réussis, 2 échecs | +10 tests (D-4 et D-5), +10 réussis, 0 nouvel échec |
| MySQL 8.0.33 | Tests D-4 et D-5 | **10 réussis** (121 assertions) | — | — |
| MySQL 8.0.33 | Suite complète (`phpunit -c phpunit-mysql8.xml tests`) | **1 204 tests : 1 197 réussis, 7 échecs, 1 avertissement PHPUnit** | 1 194 : 1 187 réussis, 7 échecs, 1 avertissement | +10 tests, +10 réussis ; **liste des échecs identique** (comparaison par script) |
| MySQL 8.0.33 | Rejeu des 5 échecs liés au nom de base (`gestok_test`) | **5 réussis** | 5 réussis | identique |

**Échecs, tous antérieurs à H2d et non attribuables à D-4 ni à D-5 :**
- MariaDB : `AuthenticationTest::test_users_can_logout` et `ExampleTest` (`GET /` renvoie 404), les 2 échecs Breeze historiques ;
- MySQL 8 : ces 2 échecs, plus les 5 garde-fous liés au nom de la base (`CorrectifsFinauxTransactionsTest` × 3, `Lot3NumerotationConcurrenceTest::test_34_…`, `SchemaBaseDeTestTest::test_les_tests_ciblent_la_base_isolee`), qui réussissent sur `gestok_test`.

L'avertissement PHPUnit existait déjà : `Tests\Support\GardeBaseDeTest` n'étend pas `TestCase`.

### 13.8 Réserves

- **Signature de `AutorisationEcriture::permet()` et `autorisationOuverte()` :** un paramètre facultatif `?string $nature` a été ajouté en fin de liste. Les appels existants restent compatibles.
- **`figerAuParametrage` :** son autorisation est de nature `gel`, mais le chemin est aujourd'hui pratiquement inatteignable, car les règles H2b refusent de modifier le stock initial d'un article qui a des mouvements. Constaté, non modifié (hors périmètre).
- **Rapports antérieurs** (H1, H2, H2c-6) : ils citent encore `RegularisationStockInitial::enCours` comme mécanisme de l'époque. Non modifiés : ce sont des documents historiques.

## Points nécessitant une décision

| Réf. | Décision demandée | Choix appliqué en H2d |
|---|---|---|
| D-1 | Protéger le coût du stock initial (`cout_stock_initial`, `cout_stock_initial_fige_le`), propriété de `CoutStockInitial` et non du registre | Protégé, car c'est une « valorisation associée au stock initial » (§ 4.1 de la demande) |
| D-2 | Refuser la suppression Eloquent d'un article qui a des mouvements (cascade du journal) | Refusée ; un article sans mouvement reste supprimable |
| D-3 | Outil de test `EtatStockHistorique` (écriture par `DB::table` pour les états de départ) | Retenu ; réservé aux tests, aucune voie ajoutée à l'application |
| D-4 | Drapeau `RegularisationStockInitial::enCours`, désormais sans effet | **Traité (§ 13) : supprimé** après démonstration de son absence de rôle |
| D-5 | `CoutStockInitial::correctionEnCours` coexiste avec l'autorisation à usage unique | **Traité (§ 13) : unifié** ; drapeau supprimé, remplacé par l'autorisation de nature « correction » |
| D-6 | Réserve H2c-6 : régularisation passée de 1 à 3 tentatives | **Validé** : 3 tentatives maintenues |

D-1, D-2 et D-3 sont validés.

## Fichiers créés et modifiés

**Créés (application) :**
- `app/Stock/Protection/EcritureStockInterdite.php`
- `app/Stock/Protection/AutorisationEcriture.php`
- `app/Stock/Protection/DetientUneAutorisationEcriture.php`
- `app/Stock/Protection/GardeEcrituresStock.php`
- `app/Stock/Protection/RequeteArticle.php`
- `app/Stock/Protection/RequeteMouvementStock.php`

**Modifiés (application)** : voir le § 13.5 pour l'état après D-4 et D-5.

| Fichier | Modification |
|---|---|
| `app/Models/Article.php` | Garde `saving` H2d, `newEloquentBuilder` |
| `app/Models/MouvementStock.php` | Garde `creating` en premier, `updating` et `deleting` immuables, `newEloquentBuilder` |
| `app/Stock/RegistreStock.php` | Trait d'autorisation, 6 écritures enveloppées, `ecrireArticle` |
| `app/Stock/CoutStockInitial.php` | Trait d'autorisation, 3 écritures enveloppées, `autorisationCout` ; D-5 : drapeau `correctionEnCours` remplacé par `correctionAutorisee()` et les natures `gel` et `correction` |
| `app/Stock/RegularisationStockInitial.php` | D-4 : drapeau `enCours` supprimé |
| `app/Stock/Protection/AutorisationEcriture.php`, `DetientUneAutorisationEcriture.php`, `GardeEcrituresStock.php` | D-5 : nature facultative de l'autorisation, exigée par la garde du modèle pour le coût |

**Créés (tests) :**
- `tests/Feature/Stock/H2dProtectionModelesStockTest.php`
- `tests/Feature/Stock/H2dAnciensMecanismesTest.php` (D-4 et D-5, 10 tests)
- `tests/Support/EtatStockHistorique.php`
- `docs/RAPPORT_H2D_PROTECTION_MODELES_STOCK.md`

**Modifiés (tests) :** 44 fichiers de jeux d'essai (§ 8.1), 152 insertions et 102 suppressions.

**Non modifiés :**
- migrations, schéma, déclencheurs SQL ;
- contrôleurs, permissions, rôles, vues, routes ;
- `App\Etats\Valorisation` (CMUP) ;
- inventaires (`GestionInventaires`, `AnalyseInventaire`).

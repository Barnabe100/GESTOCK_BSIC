# GESTOK : lot H1, diagnostic technique du stock et de sa valorisation

| | |
|---|---|
| **Date** | 15-12-2026 |
| **Branche examinée** | `feature/etats-stock-cmup`, HEAD `999ff68` |
| **Référence** | `docs/REEVALUATION_STOCK_INVENTAIRE_FEUILLE_DE_ROUTE.md` (version 2) |
| **Nature** | Diagnostic en lecture seule. Aucun code, aucune migration, aucune donnée, aucune configuration modifiés. |

---

## 0. Résumé exécutif

1. **Deux sources de vérité qui divergent.** GESTOK porte deux versions du stock :
   - la colonne `articles.stock_disponible` (la « projection »), qui sert aux contrôles opérationnels : livraison, rebut, quantités accordées et tableaux de bord ;
   - le « registre », c'est-à-dire `stock_initial` plus les mouvements, qui sert aux états PDF et Excel et au CMUP.

   Rien ne garantit qu'elles restent égales. Quatre chemins les font diverger sans trace :
   - le paramétrage écrase la projection ;
   - la création d'un article accepte une projection sans mouvement ;
   - le stock initial reste modifiable après des mouvements ;
   - la régularisation du stock initial ne touche que le registre.
2. **Six chemins d'écriture du stock par l'interface, aucun point d'entrée unique.** Ce sont la création d'un article, le paramétrage, le rebut, la livraison, la réception et la régularisation du stock initial. Un septième chemin écrit le coût du stock initial. Aucune garde au niveau des modèles n'empêche une écriture directe de `stock_disponible`, ni la modification ou la suppression d'un mouvement. Le déclencheur en base ne protège que l'origine d'un mouvement.
3. **La chronologie est libre.** Réceptions et rebuts acceptent n'importe quelle date : passée, antérieure à la commande ou future. Comme le CMUP est recalculé à chaque état, une saisie antidatée **réécrit la valorisation des périodes passées**. Reproduction : le CMUP d'une sortie déjà valorisée passe de 100 à 200, et sa valeur de 500 à 1 000.
4. **La mise au rebut n'est ni transactionnelle ni verrouillée.** Elle contrôle aussi la projection plutôt que le registre : une projection gonflée permet de rebuter un stock qui n'existe pas (reproduction : registre à −28).
5. **Les données réelles ne sont pas accessibles depuis cet environnement.** La seule base présente est la base de test locale `gestok_test`, qui est vide (0 article, 0 mouvement). Les constats sur les données restent donc **à établir**. Un jeu de 17 requêtes SQL en lecture seule est fourni (annexe A), validé sur une instance jetable. Il est à exécuter par vous, avec un compte en lecture seule, sur une copie ou sur la production.
6. **Le code porte la signature de quatre anomalies historiques probables** (§ 5.2) :
   - mouvements absents avant le 31-05-2026 ;
   - double comptage P1-04 ;
   - livraisons partielles non transactionnelles ;
   - stocks initiaux négatifs.

   Leur présence en production se vérifie avec les requêtes Q11, Q13, Q15 et Q09.

**Gravité :** 4 anomalies critiques, 6 élevées, 9 moyennes, 6 faibles ou informatives (§ 4).

---

## 1. Architecture actuelle de la gestion du stock

### 1.1 Données

| Élément | Table et colonne | Type | Rôle actuel |
|---|---|---|---|
| Stock disponible | `articles.stock_disponible` | `int NOT NULL DEFAULT 0` | Projection opérationnelle : contrôles de livraison, de rebut et d'attribution ; listes ; tableaux de bord ; alertes |
| Stock initial | `articles.stock_initial` | `int NOT NULL DEFAULT 0` | Position d'ouverture du registre, **non datée** (comptée à partir de `articles.created_at`) |
| Coût du stock initial | `articles.cout_stock_initial`, `cout_stock_initial_fige_le` | `decimal(10,2)`, `timestamp` | Figé au premier mouvement (R-03) |
| Prix de la fiche | `articles.prix_unitaire` | `decimal(10,2) NULL` | Coût provisoire du stock initial avant le gel ; prix proposé aux commandes |
| Premier paramétrage | `articles.parametre_le` | `timestamp NULL` | Éligibilité au catalogue ; non utilisé pour dater le stock initial |
| Mouvements | `mouvement_stocks` | voir 1.2 | Registre ; source des états et du CMUP |
| Réceptions | `receptions_commandes` | `jeton` unique, `date_reception`, `quantite_totale` | Anti-rejeu et trace des réceptions |
| Lignes de commande | `article_commande` | `quantite`, `quantite_livree`, `quantite_restante`, `prix_unitaire` | Reste à recevoir, prix des entrées |
| Lignes de demande | `article_demande` | `quantite`, `quantite_accordee` | Quantités livrées |
| Journaux du stock initial | `corrections_cout_stock_initial`, `regularisations_stock_initial` | ajout seul | Trace des corrections exceptionnelles |

### 1.2 Structure réelle de `mouvement_stocks`

Structure lue sur une instance migrée :

| Colonne | Type | Remarque |
|---|---|---|
| `id` | `bigint` auto | Seul critère d'ordre au sein d'une même date |
| `article_id` | FK `articles`, **`ON DELETE CASCADE`** | La suppression d'un article supprime ses mouvements |
| `user_id` | FK `users`, `ON DELETE SET NULL` | |
| `type` | `enum('ENTREE','SORTIE','REBUT','AJUSTEMENT')` | `AJUSTEMENT` n'est **jamais produit** par l'application, ni aujourd'hui ni dans l'historique Git ; il est ignoré par les états |
| `source_type`, `source_id`, `reference_source` | `varchar(30)`, `bigint`, `varchar(100)` | Origine. Relation polymorphe **sans clé étrangère**. Index `(source_type, source_id)` |
| `quantite` | `int` | **Non signé par convention.** Le signe découle du type. Aucune contrainte `> 0` |
| `prix_unitaire` | `decimal(15,2) NULL` | Renseigné pour les entrées seulement. Sorties et rebuts valorisés à la volée |
| `motif` | `text NULL` | |
| `date_mouvement` | **`date NULL`** | Date métier, sans heure, **facultative** |
| `created_at`, `updated_at` | `timestamp` | Horodatage technique |

Aucun index n'existe sur `(article_id, date_mouvement, id)`.

Déclencheurs créés par la migration `2026_11_30_000002` (si les privilèges le permettent) :
- `mouvements_origine_immuable` : refuse la modification d'une origine déjà renseignée ;
- `demandes_interdire_suppression_si_mouvements`.

Rien ne protège la quantité, la date, le type ou le prix d'un mouvement, ni sa suppression.

### 1.3 Composants

| Couche | Composant | Rôle sur le stock |
|---|---|---|
| Contrôleurs | `ArticleController` (`store`, `update`, `miseRebut`, `destroy`) | Création, paramétrage, rebut, archivage |
| | `DemandeController::livrer` | Sorties (livraison) |
| | `DemandeController::valider` | Lecture verrouillée de la projection pour les quantités accordées |
| | `CommandeController::livrer` | Entrées (réception) |
| | `CoutStockInitialController` | Correction du coût et régularisation du stock initial négatif |
| | `MouvementStockController::index` | Consultation seule |
| Services | `App\Stock\CoutStockInitial` | Gel et correction du coût d'ouverture |
| | `App\Stock\RegularisationStockInitial` | Régularisation tracée d'un stock initial négatif |
| | `App\Stock\OrigineMouvement` | Catalogue des origines (`INVENTAIRE`, `AJUSTEMENT`, etc. déjà déclarées) |
| | `App\Etats\Valorisation` | Moteur CMUP : seule source des états et de la fiche article |
| | `App\Etats\EtatsStock`, `EtatsDemandes` | Quantités et valeurs des états |
| | `App\TableauxDeBord\*` | Indicateurs (projection et mouvements) |
| Modèles | `Article::booted()` (`saving`) | `parametre_le` figé ; coût figé ; stock initial négatif refusé. **Aucune garde sur `stock_disponible` ni sur le stock initial positif après des mouvements** |
| | `MouvementStock::booted()` | Gel du coût au premier mouvement (`creating`) ; cohérence et immuabilité de l'origine |
| Commandes Artisan | `gestok:stock:couts-initiaux`, `gestok:stock:stocks-initiaux-negatifs` | Lecture, ou écriture par les services ci-dessus (option `--article`, compte autorisé, motif) |
| | `gestok:stock:diagnostic-p104`, `gestok:verifier-protections-base` | Lecture seule |
| Migrations avec écriture de données | `2026_11_29_000006` (rattachement des anciennes origines), `2026_11_30_000001` (`parametre_le`) | N'écrivent ni la quantité ni la projection |
| Seeders | `RolesAndPermissionsSeeder`, `UserSeeder`, etc. | **Aucun article ni mouvement** |
| Import | `App\Imports\UsersImport` | Utilisateurs seulement. **Aucun import d'articles ou de stock** |
| Événements, observateurs, files, tâches planifiées | absents (`app/Events`, `app/Listeners`, `app/Observers`, `app/Jobs` inexistants ; `Kernel::schedule` vide) | Aucun traitement automatique du stock |
| Procédures stockées | aucune | |

### 1.4 Qui lit quoi

| Consommateur | Source |
|---|---|
| Livraison, rebut, quantités accordées, avertissement à l'ajout d'une ligne de demande | **Projection** |
| Liste et fiche des articles, alertes « critique », tableaux de bord (ruptures, alertes), export des articles, `StockParArticleExport` | **Projection** |
| États de stock (quantité, valorisé, entrées, sorties, final), CMUP de la fiche article, valorisation des demandes | **Registre** (stock initial compté depuis `created_at`, mouvements datés, `AJUSTEMENT` ignorés) |
| Graphique mensuel des tableaux de bord (`Indicateurs::mouvements`) | Registre (mouvements bruts) |

**Conséquence :** un même article peut afficher un stock dans sa liste et un autre dans l'état de stock du jour. Tous les écarts de la section 4 se répercutent ainsi.

---

## 2. Liste exhaustive des chemins d'écriture

Recherche effectuée sur `app/`, `routes/`, `database/seeders/`, `database/migrations/` et l'historique Git. Méthodes recherchées :
- Eloquent : `save`, `update`, `create`, `forceFill`, `increment`, `decrement`, `delete` ;
- Query Builder : `DB::table`, `DB::statement`, `DB::unprepared`, `DB::raw` ;
- SQL brut ;
- seeders, commandes Artisan, imports, tâches.

### 2.1 Chemins qui modifient la quantité en stock

| # | Fichier et méthode | Opération métier | Champs modifiés | Contrôles existants | Risque de contournement du futur `RegistreStock` |
|---|---|---|---|---|---|
| W1 | `ArticleController::store` (l. 40-80) | Création d'un article | `stock_initial` = 0 (forcé), **`stock_disponible` = valeur saisie** (`nullable\|integer`, négatif accepté) | Capacité `gerer-stock` ; codification | **Élevé.** La projection naît différente du registre. Le formulaire n'affiche pas le champ, mais le serveur l'accepte |
| W2 | `ArticleController::update`, branche « popup Stock » (l. 136-170) | Paramétrage : prix, stock initial, stock disponible, seuil | `prix_unitaire`, **`stock_initial`**, **`stock_disponible`**, `stock_securite` ; puis `CoutStockInitial::figerAuParametrage` | `gerer-stock` ; stock initial entier, non négatif, pas de modification d'un négatif existant. **Ni verrou ni transaction. Aucun contrôle de `stock_disponible`. Aucun contrôle de l'existence de mouvements** | **Critique.** Écrasement libre de la projection (C-01) et réécriture rétroactive de l'ouverture du registre |
| W3 | `ArticleController::miseRebut` (l. 243-330) | Mise au rebut | `stock_disponible` −q (décrément non conditionnel) ; mouvement `REBUT` (`date_mouvement` = date saisie) | `gerer-stock` ; quantité ≥ 1 ; motif ; date valide. Contrôle `stock_disponible >= q` **lu sans verrou. Pas de transaction** | **Élevé.** Non atomique (E-01). Date libre |
| W4 | `DemandeController::livrer` (l. 832-1010) | Livraison d'une demande | `stock_disponible` −q (décrément conditionnel `>= q`) ; mouvements `SORTIE` (origine `DEMANDE`, `date_mouvement` = `now()`) ; demande et journal | Politique `livrer` (`traiter-demandes`). Transaction (3 tentatives). Verrous : demande, puis lignes, puis articles par identifiant croissant. Anti-rejeu (sortie existante, ancien motif compris). Contrôle global avant écriture | Faible sur le fond (modèle de référence pour H2), mais contrôle sur la projection, pas sur le registre |
| W5 | `CommandeController::livrer` (l. 366-489) | Réception d'une commande | `stock_disponible` +q (`increment`) ; mouvement `ENTREE` (prix de la ligne, origine `COMMANDE`, `date_mouvement` = date saisie) ; ligne de commande ; `receptions_commandes` ; statut de la commande | Capacité `receptionner-commandes` (Gestionnaire). Transaction (1 tentative). Verrous : commande, lignes, puis chaque article **dans l'ordre des lignes**. Jeton anti-rejeu. Quantité ≤ reste. **Date libre** (`required\|date`) | **Élevé** sur la chronologie (C-03) ; risque d'interblocage (§ 6) |
| W6 | `RegularisationStockInitial::regulariser`, appelé depuis `CoutStockInitialController::regulariserStockInitial` et la commande `gestok:stock:stocks-initiaux-negatifs --article` | Régularisation d'un stock initial négatif | `stock_initial` (nouvelle valeur ≥ 0) ; journal | Permission `corriger-cout-stock-initial`. Motif de 10 caractères au moins. Transaction et verrou de l'article | **Moyen.** Modifie le registre sans la projection (par conception), donc crée un écart |

### 2.2 Chemins qui modifient la valorisation sans modifier la quantité

| # | Fichier et méthode | Opération | Champs | Contrôles | Risque |
|---|---|---|---|---|---|
| V1 | `MouvementStock::booted` → `CoutStockInitial::figerAuPremierMouvement` | Gel du coût au premier mouvement | `cout_stock_initial` = `prix_unitaire` (`DB::raw`), `cout_stock_initial_fige_le` | Requête conditionnelle (`whereNull`, `stock_initial > 0`). Test d'existence hors verrou (course sans effet grâce au `whereNull`) | Faible |
| V2 | `CoutStockInitial::figerAuParametrage` (depuis W2) | Gel lors d'un paramétrage tardif | idem | Conditions sur l'ancien stock initial et l'existence de mouvements | Faible |
| V3 | `CoutStockInitial::corriger`, appelé par `CoutStockInitialController::corriger` et la commande `gestok:stock:couts-initiaux --article` | Correction exceptionnelle du coût | `cout_stock_initial`, `cout_stock_initial_fige_le` ; journal | Permission dédiée, motif, transaction, verrou | **Moyen.** Change rétroactivement la valeur des sorties passées (§ 4, AC-11) |
| V4 | `ArticleController::update` (W2) | Prix de la fiche | `prix_unitaire` | Aucun contrôle de valeur (`prix_unitaire` non validé) | Faible : n'affecte le CMUP qu'avant le gel |

### 2.3 Chemins indirects ou potentiels

Aucun n'est utilisé par l'interface aujourd'hui.

| # | Mécanisme | Effet | Exposition actuelle | Risque pour H2 |
|---|---|---|---|---|
| P1 | `Article` : `stock_disponible` et `stock_initial` dans `$fillable` | Tout `update()` ou `create()` peut écrire le stock | Utilisé par W1 et W2 | **Critique** tant qu'aucune garde n'existe au niveau du modèle |
| P2 | `MouvementStock` : `update()`, `delete()`, `forceFill`, Query Builder | Modification de la quantité, de la date, du type ou du prix, et suppression de mouvements | Aucune route. Vérifié possible (R-08) | **Élevé.** Le registre n'est pas immuable |
| P3 | Query Builder et SQL direct sur `articles` ou `mouvement_stocks` | Contournement de toute garde Eloquent | Aucun dans le code | **Élevé.** Seul un déclencheur en base peut l'empêcher |
| P4 | Cascades SQL : `categories` → `articles` → `mouvement_stocks`, `type_articles` → `articles`, `articles` → `article_commande` et `article_demande` | La suppression physique d'une catégorie, d'un type ou d'un article efface les mouvements | Les contrôleurs n'archivent que logiquement. Aucune route de suppression physique | **Moyen.** Destruction du registre au premier `DELETE` direct ou futur |
| P5 | Suppression physique d'une commande | `article_commande` et `receptions_commandes` supprimés en cascade ; mouvements orphelins (pas de clé étrangère sur `source_id`) | `CommandeController::destroy` archive logiquement | Faible |
| P6 | Usines (`database/factories`) | Création d'articles en test | Tests seulement | Nul |
| P7 | Migrations futures | Toute migration de données | Les migrations existantes ne touchent pas la quantité | À encadrer (A-23) |

**Bilan :** 6 chemins écrivent la quantité (W1 à W6), et aucun ne passe par un point commun.
- La **projection** est écrite par W1, W2, W3, W4 et W5. W1 et W2 l'écrivent sans aucun mouvement.
- Le **registre** est écrit par W3, W4 et W5 (mouvements), et par W2 et W6 (ouverture, c'est-à-dire le stock initial). W6 ne met pas la projection à jour.
- Seuls W3, W4 et W5 écrivent à la fois la projection et le registre. Parmi eux, seuls W4 et W5 le font de façon transactionnelle.

---

## 3. Fonctionnement actuel du CMUP

### 3.1 Règles implémentées (`App\Etats\Valorisation`)

1. **Ouverture.** Le stock initial est valorisé par `CoutStockInitial::ouverture` :
   - coût figé ;
   - à défaut, prix de la fiche tant qu'aucun mouvement n'existe ;
   - « à régulariser » (non déterminable) si des mouvements précèdent le gel.

   Un stock initial négatif n'a jamais de coût.
2. **Ordre de traitement.** Mouvements ayant une `date_mouvement` non nulle, triés par `date_mouvement` puis par `id`. Les mouvements **sans date sont ignorés**.
3. **Entrée.** `CMUP = (max(stock,0) × CMUP + q × prix) / (max(stock,0) + q)`. Si le stock est nul ou négatif, le CMUP vaut le prix de l'entrée. Une entrée sans prix rend le CMUP non déterminable (`entree_sans_prix`) jusqu'à une entrée valorisée sur un stock nul ou négatif.
4. **Sortie et rebut.** Le stock diminue, le CMUP ne change pas. La valeur est calculée **au moment de l'état** : (stock avant × CMUP) − (stock après × CMUP), chaque terme arrondi. **Elle n'est jamais enregistrée.**
5. **`AJUSTEMENT`.** Ignoré et signalé (`ajustement_ignore`).
6. **Stock initial et date.** Le stock initial est compté seulement à partir de `articles.created_at`, pas de `parametre_le`.
7. **Précision.** Arrondi au franc des valeurs ; CMUP présenté à deux décimales.
8. **Fonctions temporelles.**
   - `etatA` donne le CMUP en fin de journée.
   - `etatAuMoment` donne le CMUP à un instant :
     - mouvements des jours précédents ;
     - mouvements du jour enregistrés (`created_at`) avant cet instant.
   - `cmupAvant` donne le CMUP juste avant un mouvement.
   - `entreeLeJour` signale l'ordre inconnu dans une journée.
9. **Pas de mémorisation.** Toute la chronologie est rejouée à chaque appel (`Valorisation::pour`), y compris pour l'accesseur `Article::cmp`.

### 3.2 Points forts

- Aucun coût inventé : le CMUP vaut `null` avec sa cause.
- Ordre de traitement déterministe (date, puis identifiant).
- Coût d'ouverture figé (R-03) et journalisé.
- Somme des valeurs exacte au franc.

### 3.3 Faiblesses

| Faiblesse | Effet vérifié |
|---|---|
| Recalcul complet, sans valeur figée | Toute saisie antidatée, toute correction du coût initial et toute modification du stock initial **changent les états des périodes passées** (R-03, R-05, R-10) |
| Date métier libre et sans heure | Une réception datée du passé s'intercale avant des sorties déjà valorisées : CMUP 100 → 200 et valeur 500 → 1 000 (R-05) |
| Mouvement futur | Compté immédiatement dans la projection, mais absent des états jusqu'à sa date. Le « stock du jour » des états diffère donc de la projection (R-06b) |
| Mouvement sans date | Ignoré par la valorisation et les états, mais compté dans les sommes brutes et la projection (R-12) |
| Ordre au sein d'une journée = ordre des identifiants | Déterministe, mais une réception du jour saisie après une livraison du jour est traitée après elle, ce qui est conforme à la saisie (R-11) |
| Stock initial daté par `created_at` | L'état d'une période antérieure au paramétrage compte un stock initial déclaré plus tard |
| `AJUSTEMENT` sans sens | Sans effet aujourd'hui (aucun produit), mais bloque l'inventaire tant que H4 n'est pas fait |

**Réponse à la question posée :** oui, une réception ou une sortie antidatée modifie la valorisation d'une période passée. C'est démontré (R-05) pour une réception de commande saisie aujourd'hui et datée du 20-01-2026 : le CMUP au 31-01-2026, le CMUP d'une sortie du 01-02-2026 et la valeur de cette sortie sont tous trois modifiés. Un rebut antidaté (R-06d) modifie de la même façon les quantités et les valeurs antérieures.

---

## 4. Anomalies détectées dans le code

Échelle de gravité :
- **Critique** : fausse le stock ou la valorisation sans trace ;
- **Élevée** : permet une incohérence dans des conditions courantes ;
- **Moyenne** : incohérence dans des conditions particulières, ou erreur visible ;
- **Faible** : qualité ou risque latent.

« R-xx » renvoie aux reproductions de l'annexe B.

| # | Gravité | Anomalie | Conséquences métier | Vérification |
|---|---|---|---|---|
| **AC-01** | **Critique** | Le paramétrage (W2) écrit `stock_disponible` librement (positif ou négatif), sans mouvement, sans journal, sans verrou. Le champ du formulaire est modifiable (`bg-light` seulement, ni `readonly` ni contrôle serveur) | Stock opérationnel faux ; livraisons acceptées ou refusées à tort ; écart permanent avec les états ; mise à jour perdue si une livraison a lieu pendant que la fenêtre est ouverte | R-02a : 15 → 999, aucun mouvement. R-02b : −7 accepté. `ArticleController.php:159-164`, `resources/views/articles/index.blade.php:301` |
| **AC-02** | **Critique** | Le stock initial (positif) reste modifiable après des mouvements ; seul le passage par une valeur négative est gardé | Ouverture du registre réécrite ; états de toutes les périodes passées modifiés ; projection non suivie | R-03 : 10 → 50 après une entrée de 5 ; état de janvier, stock de fin 15 → 55 ; registre 55, projection 15. `ArticleController.php:145-165`, `Article.php:55-62` |
| **AC-03** | **Critique** | Dates des réceptions libres (passé, avant la commande, futur) ; aucun plancher, aucune borne | Valorisation des périodes closes réécrite ; états non reproductibles ; stock futur visible immédiatement | R-05 (CMUP 100 → 200), R-06a (01-01-2020 accepté pour une commande du 01-03-2026), R-06b (01-01-2099 accepté). `CommandeController.php:371` |
| **AC-04** | **Critique** | Aucun point d'entrée unique et aucune garde au niveau des modèles : `stock_disponible` dans `$fillable`, mouvements modifiables (quantité, date, type) et supprimables | Toute évolution future peut réintroduire un écart ; registre non immuable ; le futur `RegistreStock` est contournable | R-08, R-08b. `Article.php:11-21`, `MouvementStock.php` (pas de garde `updating` hors origine, pas de `deleting`) |
| **AC-05** | Élevée | Mise au rebut (W3) sans transaction ni verrou : contrôle puis décrément non conditionnel, mouvement écrit séparément (E-01) | Projection négative possible en concurrence ; décrément sans mouvement en cas d'erreur entre les deux écritures | Lecture du code `ArticleController.php:262-312` (non reproductible sans concurrence réelle) |
| **AC-06** | Élevée | Date des rebuts libre (futur et passé) | Rebut futur visible dans la projection mais pas dans les états ; rebut antidaté qui réécrit le passé | R-06c (31-12-2099), R-06d (01-06-2019, avant tout mouvement) |
| **AC-07** | Élevée | Les contrôles de disponibilité (livraison, rebut, quantités accordées) portent sur la projection | Une projection gonflée (AC-01, AC-08) autorise des sorties sans stock réel : registre négatif, valorisation indéterminée | R-07 : rebut de 30 accepté pour un registre de 2 ; registre −28 ; anomalie `stock_negatif` |
| **AC-08** | Élevée | La création d'un article (W1) accepte `stock_disponible` et force `stock_initial` à 0 | Article né avec un écart égal au stock saisi, sans mouvement ni coût | R-01 : projection 40, registre 0. `ArticleController.php:45,68` |
| **AC-09** | Élevée | Écrasement de la projection par le paramétrage sans verrou, pendant les livraisons (mise à jour perdue) | La sortie existe dans le registre mais disparaît de la projection | Analyse : W2 n'a ni transaction ni `lockForUpdate`, alors que W4 verrouille. Scénario : fenêtre ouverte à 50, livraison de 10 (projection 40), enregistrement de la fenêtre (projection 50) |
| **AC-10** | Élevée | Réception et livraison verrouillent les articles dans des ordres différents (lignes de commande contre identifiant croissant). La réception n'a qu'une tentative | Interblocage possible entre une réception et une livraison simultanées : erreur 500 sur la réception | Analyse : `CommandeController.php:444` dans la boucle des lignes contre `DemandeController.php:922-926`. `DB::transaction` sans nombre de tentatives à la l. 384 |
| **AC-11** | Moyenne | La correction du coût du stock initial (V3) change la valeur des sorties passées | Conforme à la décision R-03 (correction exceptionnelle), mais sans version des états | R-10 : coût 200 → 500 ; valeur d'une sortie du 15-01 : 800 → 2 000 |
| **AC-12** | Moyenne | La régularisation du stock initial négatif (W6) modifie le registre sans la projection | Écart créé à chaque régularisation | R-09 : registre 10, projection 6 |
| **AC-13** | Moyenne | Champs vides dans le paramétrage (`stock_disponible`, `stock_initial`, `stock_securite`) : valeur nulle dans une colonne `NOT NULL`, donc erreur SQL | Erreur 500 à l'écran | R-04 : HTTP 500 |
| **AC-14** | Moyenne | `date_mouvement` facultative (`NULL`) | Mouvement compté dans la projection et les sommes brutes, mais ignoré par les états et le CMUP | R-12 |
| **AC-15** | Moyenne | Mouvement futur compté dans la projection, absent des états du jour | Deux stocks « du jour » différents | R-06b |
| **AC-16** | Moyenne | Stock initial daté par `articles.created_at` et non par la date de sa déclaration | États antérieurs au paramétrage faussés si l'article a été créé avant | `Valorisation::stockInitialCompte` |
| **AC-17** | Moyenne | Cascades SQL qui suppriment les mouvements (P4) | Perte du registre en cas de suppression physique | Migrations `create_articles_table:26`, `create_type_articles_table:35`, `create_mouvement_stocks_table:18` |
| **AC-18** | Moyenne | `quantite` sans contrainte de signe ; `type` `AJUSTEMENT` accepté sans sens | Un mouvement négatif ou un ajustement inséré directement fausse les sommes brutes | R-08 (ajustement accepté) ; schéma |
| **AC-19** | Moyenne | Valeur des sorties jamais enregistrée (recalculée) | Amplifie AC-02, AC-03, AC-06 et AC-11 : pas d'état passé figé | `Valorisation::rejouer` |
| **AC-20** | Faible | Date de commande validée par `required` seulement (pas `date`, pas de borne future) | Commande future ; plancher de réception incohérent (A-17) | `CommandeController.php:150-152` |
| **AC-21** | Faible | Archivage d'un article sans contrôle du stock restant | Stock invisible dans les listes mais présent dans le registre (A-04, A-27) | `ArticleController::destroy` |
| **AC-22** | Faible | Fuseau `UTC` (`config/app.php`) | « Date du jour » des livraisons et des futurs contrôles D-02 décalée si le site n'est pas à UTC | `config/app.php:73` |
| **AC-23** | Faible | `Article::cmp` et `Valorisation::pour(null)` rejouent toute la chronologie à chaque appel | Lenteur sur de gros volumes, sans effet sur l'exactitude | `Article.php:131-136` |
| **AC-24** | Faible | Livraison : un article introuvable est ignoré en silence (`continue`) | La demande est marquée livrée sans sortie pour cette ligne (cas improbable à cause des clés étrangères) | `DemandeController.php:946-949` |
| **AC-25** | Info | Le gel du coût est déclenché par n'importe quel premier mouvement, y compris un rebut | Conforme à R-03 | — |

---

## 5. Anomalies dans les données

### 5.1 Accès aux données : constat

| Vérification | Résultat |
|---|---|
| Bases présentes sur le serveur local | `gestok_test`, plus les schémas système. **Aucune base de production ni copie** |
| Contenu de `gestok_test` | 39 migrations ; **0 article, 0 mouvement, 0 demande, 0 commande, 0 utilisateur** (base de test vidée par les tests) |
| Comptes SQL disponibles | `root@localhost` seulement (`ALL PRIVILEGES`). Aucun compte en lecture seule |
| Mesure prise | Requêtes exécutées en `SET SESSION TRANSACTION READ ONLY` et `START TRANSACTION READ ONLY` (`@@tx_read_only = 1` vérifié), puis `COMMIT` sans écriture. Aucun compte créé, aucun privilège modifié |
| Dump SQL dans le dépôt | `database/diagnostics/diagnostic_comptes_production.sql` est un script de diagnostic des comptes, pas des données |

**Conclusion : les anomalies dans les données réelles n'ont pas pu être mesurées.**

Les sections 4 et 5.2 reposent sur le code, l'historique Git et des reproductions sur une instance jetable. Aucune donnée réelle n'a été lue. Les dénombrements restent à obtenir avec l'annexe A.

### 5.2 Anomalies historiques probables (signatures déduites de l'historique Git)

Les dates sont celles des commits. **Les dates de déploiement réelles en production sont à confirmer.**

| # | Période du code concerné | Mécanisme | Signature attendue en base | Requête |
|---|---|---|---|---|
| AH-1 | Versions avant `2288ad1` (31-05-2026) : table `mouvement_stocks` inexistante | Réceptions (`increment`) et livraisons (`decrement`) sans aucun mouvement | Écarts projection/registre non expliqués ; demandes livrées sans sortie | Q01, Q11 « livrée sans sortie » |
| AH-2 | Jusqu'à `459e972` (27-11-2026, P1-04) | Première réception : `stock_initial += q` **et** entrée créée, donc double comptage | Premier mouvement = réception de quantité égale au stock initial ; écart égal au stock initial | Q13, Q02 « écart égal au stock initial » ; `gestok:stock:diagnostic-p104` |
| AH-3 | Jusqu'à `70d2ddd` (26-11-2026, L1-4b) : livraison sans transaction | Sorties écrites ligne par ligne, puis « stock insuffisant » sur une ligne suivante : sorties partielles, demande non livrée, nouvelle tentative possible | Sorties sans livraison ; doublons de sortie ; quantités différentes | Q11, Q15 |
| AH-4 | Idem | Quantité accordée nulle : sortie de 0. Quantité négative : décrément négatif (le stock augmente) | `quantite = 0` ou `< 0` sur des `SORTIE` | Q09, Q09b |
| AH-5 | Avant la migration `2026_11_29_000006` | Mouvements sans origine ; rattachés seulement si le motif et la source correspondent | Anciennes livraisons ou réceptions non rattachées | Q09 (colonnes « non rattachées ») |
| AH-6 | Jusqu'à `3b24d41` (12-12-2026) | Saisie d'un stock initial négatif | `stock_initial < 0` | Q02, `gestok:stock:stocks-initiaux-negatifs` |
| AH-7 | Depuis toujours | Paramétrage qui écrase la projection (AC-01) ; dates libres (AC-03, AC-06) ; stock initial modifié après des mouvements (AC-02) | Écarts ; mouvements futurs, antidatés, hors ordre ; réceptions avant leur commande | Q01 à Q08 |
| AH-8 | Avant `be4331d` (12-12-2026) | Coût du stock initial non figé | `stock_initial > 0` sans `cout_stock_initial_fige_le` et avec des mouvements : coût « à régulariser » | Q04 |

### 5.3 Contrôles à exécuter sur les données réelles

Le jeu de requêtes de l'annexe A couvre chaque contrôle demandé.

| Contrôle demandé | Requêtes | Résultat produit |
|---|---|---|
| Écarts projection/registre | Q01 (liste triée par écart), Q02 (synthèse) | Nombre et liste détaillée |
| Stocks négatifs | Q02 (projection, registre, stock initial), Q03 (registre négatif dans le temps) | Nombre et liste |
| Stock initial modifié après des mouvements | Q04 (paramétrage ou fiche postérieurs au premier mouvement, coût à régulariser, journaux) | Liste. **Limite :** aucun historique des valeurs du stock initial n'existe ; seuls des indices sont disponibles (`parametre_le`, `updated_at`) |
| Mouvements futurs | Q05 | Liste |
| Mouvements antidatés et hors ordre | Q06 (date métier antérieure au jour de saisie), Q07 (insérés avant un mouvement déjà enregistré) | Listes |
| Mouvements sans coût, sans date, sans origine | Q09, Q09b | Compteurs et détail |
| Incohérences entre mouvements et opérations | Q08 (réception avant commande), Q10 (origines orphelines), Q11 (demandes), Q12 et Q12b (commandes et réceptions), Q15 (doublons), Q13 (P1-04), Q14 (archivés avec stock) | Listes |
| Protections en base | Q16 | Présence des déclencheurs |

**Validation du jeu de requêtes :** toutes ont été exécutées sans erreur sur une instance MariaDB 10.11 jetable, migrée avec le schéma actuel. Sur les anomalies injectées par le banc d'essai, chacune a restitué les cas attendus :
- Q01 : 11 écarts ;
- Q03 : 2 registres négatifs ;
- Q05 : 2 mouvements futurs ;
- Q07 : 3 hors ordre ;
- Q08 : 1 réception avant commande ;
- Q09 : 1 sans date, 1 sans prix, 1 ajustement, 1 ancienne réception non rattachée ;
- Q11 : 1 demande livrée sans sortie ;
- Q13 : 1 signature P1-04.

---

## 6. Risques de concurrence et de modification directe

| # | Scénario | Mécanisme en cause | Gravité | Effet |
|---|---|---|---|---|
| RC-1 | Deux rebuts, ou un rebut et une livraison, simultanés sur le même article | W3 : lecture sans verrou, décrément non conditionnel | Élevée | Projection négative ; deux rebuts acceptés pour un stock qui n'en couvre qu'un |
| RC-2 | Paramétrage ouvert pendant une livraison ou une réception | W2 : réécriture complète sans verrou | Élevée | Mise à jour perdue ; écart définitif |
| RC-3 | Réception et livraison simultanées sur deux mêmes articles | Ordres de verrouillage différents (AC-10) | Moyenne | Interblocage. La livraison est rejouée (3 tentatives) ; la réception échoue en erreur 500, sans écriture partielle grâce à la transaction |
| RC-4 | Premier mouvement simultané sur un article | `figerAuPremierMouvement` hors verrou | Faible | Sans effet (`whereNull`) |
| RC-5 | Double soumission d'une réception | Jeton unique | Couvert | — |
| RC-6 | Double livraison | Verrou de la demande ; anti-rejeu | Couvert | — |
| RM-1 | Écriture SQL directe sur `articles.stock_disponible` | Aucun déclencheur | Élevée | Écart indétectable sans diagnostic |
| RM-2 | `UPDATE` ou `DELETE` direct sur `mouvement_stocks` (quantité, date, type, prix) | Déclencheur limité à l'origine | Élevée | Registre altéré, historique perdu |
| RM-3 | `DELETE` d'une catégorie, d'un type ou d'un article | `ON DELETE CASCADE` | Moyenne | Mouvements détruits en cascade. Les déclencheurs ne s'exécutent pas sur les cascades |
| RM-4 | Code futur qui appelle `Article::update([... 'stock_disponible' ...])` | `$fillable` | Élevée | Contournement du registre |

---

## 7. Écarts avec l'architecture cible (feuille de route version 2)

| Élément cible (§ 2.1 à 2.3) | État actuel | Écart |
|---|---|---|
| Registre plus ouverture comme source de vérité | Les états l'utilisent déjà ; les contrôles opérationnels utilisent la projection | Partiel : deux vérités en concurrence |
| Projection écrite uniquement par le service central | Écrite par W1, W2, W3, W4 et W5 ; pas par W6 | Total |
| Service `RegistreStock`, point d'entrée unique | Absent ; 6 chemins indépendants | Total |
| Garde des modèles (`stock_disponible` ; stock initial après le premier mouvement ; mouvement non modifiable ; pas de date future) | Garde du stock initial négatif seulement ; origine immuable | Quasi total |
| Invariant vérifié (diagnostic et tests) | `gestok:stock:diagnostic-p104` ne couvre que la signature P1-04 | Total |
| Stock initial verrouillé après le premier mouvement | Modifiable (AC-02) | Total |
| Paramétrage sans écriture du stock (C-01) | Écriture libre (AC-01) | Total |
| Rebut transactionnel, verrouillé, à la date du jour (E-01) | Ni transaction ni verrou ; date libre | Total |
| Livraison intégrale, par le registre | Intégrale et transactionnelle ; écrit elle-même | Faible : modèle à extraire dans le service |
| Réception inchangée sur le fond, par le registre | Transactionnelle, avec anti-rejeu ; date libre ; ordre de verrouillage différent | Moyen |
| Régularisation du stock initial par le registre | Service autonome qui ne touche pas la projection | Moyen |
| Plancher chronologique et bornes (D-02) | Inexistants | Total |
| Index `(article_id, date_mouvement, id)` | Absent | Total |
| Colonnes `sens` et `inventaire_ligne_id` | Absentes | Total (prévu au lot H2) |
| CMUP : règles conservées ; ajustements signés ; quantité à un instant | Règles conformes ; ajustements ignorés ; pas de fonction « quantité à un instant » | Prévu au lot H4 |
| États des périodes passées stables | Réécrits par AC-02, AC-03, AC-06 et AC-11 | Total jusqu'à H2 et H3 |

---

## 8. Recommandations techniques pour H2, H3 et H4

### 8.1 H2 : registre central

1. **`App\Stock\RegistreStock`**, avec une méthode par opération :
   - `receptionner` ;
   - `livrer` ;
   - `rebuter` ;
   - `regulariserStockInitial` ;
   - plus tard `regulariserInventaire`.

   Chaque méthode porte, dans une seule transaction avec un nombre de tentatives (3, comme la livraison), les étapes suivantes :
   1. verrou des articles **toujours par identifiant croissant** (corrige AC-10) ;
   2. contrôle sur la quantité **verrouillée** ;
   3. création du mouvement ;
   4. mise à jour de la projection par **décrément ou incrément conditionnel** ;
   5. journal.
2. **Extraire sans changer le comportement :**
   - `DemandeController::livrer` sert de référence (anti-rejeu, contrôle global, quantités nulles égales à une livraison sans mouvement) ;
   - `CommandeController::livrer` garde le jeton, le reste à recevoir et le statut.

   Les tests existants servent de tests de référence.
3. **Rebut (E-01) :**
   - passage par le registre ;
   - date imposée par le serveur (A-16), à appliquer dès H2 ou en H3 selon votre arbitrage ;
   - motif conservé.
4. **Paramétrage (C-01) :**
   - retirer `stock_disponible` du traitement serveur de W2 et de W1 ;
   - afficher le champ en lecture seule ;
   - refuser le stock initial dès qu'un mouvement existe ;
   - avant le premier mouvement, aligner la projection sur le stock initial dans la même écriture.
   - Valider `prix_unitaire` et `stock_securite`, et traiter les champs vides (corrige AC-13).
5. **Garde des modèles :**
   - `Article` : écriture de `stock_disponible` refusée hors d'un indicateur « registre en cours », sur le modèle de `RegularisationStockInitial::enCours()` ; retrait de `stock_disponible` du `$fillable` ;
   - `MouvementStock` : `updating` refusé (sauf, éventuellement, des champs descriptifs), `deleting` refusé, `quantite > 0` exigée, `date_mouvement` obligatoire.
6. **Défense en base** (migration à documenter, non exécutée) :
   - déclencheurs `BEFORE UPDATE` et `BEFORE DELETE` sur `mouvement_stocks` pour la quantité, la date, le type, le prix et la suppression ;
   - même logique et mêmes limites de privilèges que `ProtectionsBase`.

   À arbitrer : un déclencheur sur `articles.stock_disponible` est délicat, car il devrait distinguer le registre.
7. **Commande de diagnostic** `gestok:stock:diagnostic-coherence`, en lecture seule, avec sortie CSV : elle reprend Q01 à Q16 et l'invariant. Elle était prévue en H1 par la feuille de route, mais n'a pas été créée, parce que la présente mission interdit toute modification du code. Elle servira aux tests de H2.
8. **Colonnes** (migration à créer et à documenter, non exécutée) : `sens`, `inventaire_ligne_id` unique, index `(article_id, date_mouvement, id)`.
9. **Régularisation du stock initial négatif :** la faire passer par le registre, et décider si elle ajuste la projection (AC-12). Voir le point de décision P-05.

### 8.2 H3 : chronologie (D-02)

1. **Plancher par article,** calculé sous verrou : le plus grand entre la date du dernier mouvement (ou la création de l'article), la date de la commande pour une réception, et le dernier comptage non validé (D-01).
2. **Bornes :**
   - livraison et rebut à la date du jour, fixée par le serveur ;
   - réception entre le plancher et aujourd'hui ;
   - date de commande jamais future, avec un vrai contrôle `date` (AC-20).
3. **Anciens mouvements futurs** (Q05) : plancher limité à aujourd'hui, comme le recommande A-15, et signalement.
4. **Fuseau horaire :** fixer la « date du jour » sur le fuseau local du site (AC-22, P-07).
5. **Tests :** le scénario R-05 doit devenir impossible, et les états d'une période passée doivent rester identiques après toute nouvelle saisie.

### 8.3 H4 : valorisation et états

1. Traiter `AJUSTEMENT` avec `sens` : un ajustement positif est une entrée au CMUP courant (sans changer le CMUP) ; un ajustement négatif est une sortie au CMUP. Les anciens ajustements sans sens restent ignorés et signalés.
2. Ajouter la quantité du registre à un instant (`quantiteA`) et l'utiliser pour comparer la projection au registre.
3. Dater le stock initial par sa déclaration plutôt que par `created_at` ? Ce changement modifierait des états existants : voir le point de décision P-06.
4. Présenter les ajustements distinctement dans les 10 états (A-09).
5. **Option à arbitrer :** mémoriser la valeur des sorties lors de leur enregistrement, pour figer les états. Une fois H3 en place, ce n'est pas indispensable, car le passé ne peut plus être réécrit.

---

## 9. Fichiers et composants concernés par les prochains lots

| Lot | Fichiers et composants |
|---|---|
| **H2** | Nouveau : `app/Stock/RegistreStock.php`. Modifiés :<br>• `app/Http/Controllers/ArticleController.php` (`store`, `update`, `miseRebut`) ;<br>• `app/Http/Controllers/DemandeController.php` (`livrer`, lecture verrouillée dans `valider`) ;<br>• `app/Http/Controllers/CommandeController.php` (`livrer`) ;<br>• `app/Stock/RegularisationStockInitial.php`, `app/Stock/CoutStockInitial.php` (gel dans la transaction du registre) ;<br>• `app/Models/Article.php`, `app/Models/MouvementStock.php` (gardes) ;<br>• `app/Support/ProtectionsBase.php` et `gestok:verifier-protections-base` (nouveaux déclencheurs) ;<br>• `resources/views/articles/index.blade.php` (champ en lecture seule), `resources/views/articles/create.blade.php`.<br>Nouvelle commande `gestok:stock:diagnostic-coherence`. Nouvelle migration : colonnes `sens`, `inventaire_ligne_id`, index, déclencheurs. Tests de référence : `tests/Feature/*` (livraison, réception, rebut, paramétrage, régularisation) |
| **H3** | `RegistreStock` (plancher et bornes) ; `CommandeController` (`store` et `update` : date de commande) ; `resources/views/commandes/show.blade.php` (date de réception bornée) ; `resources/views/articles/index.blade.php` (date de rebut retirée ou fixée) ; `config/app.php` (fuseau, sur décision) |
| **H4** | `app/Etats/Valorisation.php`, `app/Etats/EtatsStock.php`, `app/Etats/EtatsDemandes.php`, `app/Etats/Presentation.php`, `app/Exports/Etats/*`, vues PDF des états, `app/TableauxDeBord/Indicateurs.php` (graphique mensuel : ajustements) |
| **D-01** | Tables `inventaires`, `inventaire_lignes`, `historique_inventaires` ; `RegistreStock::regulariserInventaire` ; `App\Autorisation\Capacites` ; rôles et permissions (migration idempotente) |

---

## 10. Points qui nécessitent une décision avant l'implémentation

| # | Question | Recommandation |
|---|---|---|
| **P-01** | Exécution du jeu de requêtes de l'annexe A sur les données réelles : qui l'exécute, sur quelle base (production ou copie récente), avec quel compte en lecture seule ? | Copie récente, ou production avec un compte `SELECT` seulement. Exécution par vous ; résultats transmis avant H2 |
| **P-02** | Création maintenant de la commande `gestok:stock:diagnostic-coherence`, prévue en H1 par la feuille de route mais exclue de cette mission ? | La créer au début de H2, en lecture seule, comme premier livrable |
| **P-03** | A-01 : registre plus projection gardée | Confirmer |
| **P-04** | Écarts existants entre projection et registre : en H2, faut-il conserver tels quels les écarts révélés par Q01 jusqu'à l'inventaire de reprise (A-12, A-13) ? | Oui : aucun réalignement automatique ; signalement seulement |
| **P-05** | Régularisation d'un stock initial négatif : la projection doit-elle suivre (AC-12) ? | Non pendant H2 (projection inchangée, écart signalé) ; résorption par l'inventaire de reprise |
| **P-06** | Datation du stock initial : `created_at` (actuel) ou `parametre_le` ? | Garder `created_at` (aucun changement des états existants) ; signaler les articles paramétrés après des mouvements (Q04) |
| **P-07** | Fuseau horaire de la « date du jour » (actuellement `UTC`) | Indiquer le fuseau du site ; à fixer avant H3 |
| **P-08** | Date du rebut imposée par le serveur (A-16) : en H2 avec la transaction, ou en H3 avec D-02 ? | En H2, puisque le rebut est réécrit à ce moment |
| **P-09** | Déclencheurs en base sur `mouvement_stocks` (quantité, date, type, prix, suppression) | Oui, avec la même tolérance aux privilèges que `ProtectionsBase` |
| **P-10** | Remplacement des cascades `ON DELETE CASCADE` vers les mouvements par `RESTRICT` (A-22, AC-17) | Oui, dans une migration documentée, après le diagnostic Q14 et un contrôle d'absence d'orphelins |
| **P-11** | Mouvements sans date ou de quantité nulle ou négative éventuellement révélés par Q09 | Signalés, jamais corrigés ; traités par l'inventaire de reprise |
| **P-12** | Dates de déploiement réelles des versions historiques (pour interpréter AH-1 à AH-8) | À fournir par l'exploitation |

---

## Annexe A : requêtes SQL de diagnostic, en lecture seule

**Conditions d'exécution recommandées :**
- compte disposant du seul privilège `SELECT` sur la base GESTOK ;
- vérifier d'abord `SHOW GRANTS FOR CURRENT_USER();` ;
- exécution sur une copie récente de préférence ;
- le script ouvre une transaction en lecture seule et se termine par `ROLLBACK` ;
- MariaDB 10.2 ou plus, ou MySQL 8 (fonctions de fenêtre utilisées dans Q03 et Q07).

```sql
-- GESTOK H1 : diagnostic du stock, LECTURE SEULE (SELECT uniquement).
SET SESSION TRANSACTION READ ONLY;
START TRANSACTION READ ONLY;
SELECT 'Q00 droits' AS controle, CURRENT_USER() AS compte, @@session.tx_read_only AS session_lecture_seule, DATABASE() AS base, CURDATE() AS date_du_jour;

-- Q01 Écart projection (articles.stock_disponible) / registre (stock_initial + entrées − sorties − rebuts)
SELECT 'Q01 ecart projection/registre' AS controle, a.id, a.code, a.libelle, a.archiver, a.stock_initial, a.stock_disponible,
       a.stock_initial + COALESCE(m.entrees,0) - COALESCE(m.sorties,0) AS stock_registre,
       a.stock_disponible - (a.stock_initial + COALESCE(m.entrees,0) - COALESCE(m.sorties,0)) AS ecart,
       COALESCE(m.ajustements,0) AS nb_ajustements, COALESCE(m.sans_date,0) AS nb_sans_date
FROM articles a
LEFT JOIN (SELECT article_id,
                  SUM(CASE WHEN type='ENTREE' THEN quantite ELSE 0 END) entrees,
                  SUM(CASE WHEN type IN ('SORTIE','REBUT') THEN quantite ELSE 0 END) sorties,
                  SUM(type='AJUSTEMENT') ajustements, SUM(date_mouvement IS NULL) sans_date
           FROM mouvement_stocks GROUP BY article_id) m ON m.article_id = a.id
WHERE a.stock_disponible <> a.stock_initial + COALESCE(m.entrees,0) - COALESCE(m.sorties,0)
ORDER BY ABS(a.stock_disponible - (a.stock_initial + COALESCE(m.entrees,0) - COALESCE(m.sorties,0))) DESC, a.id;

-- Q02 Synthèse des écarts
SELECT 'Q02 synthese' AS controle, COUNT(*) AS articles,
       SUM(ecart <> 0) AS articles_en_ecart, SUM(ecart > 0) AS projection_superieure, SUM(ecart < 0) AS projection_inferieure,
       SUM(ecart = stock_initial AND stock_initial > 0) AS ecart_egal_stock_initial,
       SUM(stock_disponible < 0) AS projection_negative, SUM(registre < 0) AS registre_negatif, SUM(stock_initial < 0) AS stock_initial_negatif
FROM (SELECT a.stock_initial, a.stock_disponible,
             a.stock_initial + COALESCE(SUM(CASE WHEN m.type='ENTREE' THEN m.quantite WHEN m.type IN ('SORTIE','REBUT') THEN -m.quantite ELSE 0 END),0) AS registre,
             a.stock_disponible - (a.stock_initial + COALESCE(SUM(CASE WHEN m.type='ENTREE' THEN m.quantite WHEN m.type IN ('SORTIE','REBUT') THEN -m.quantite ELSE 0 END),0)) AS ecart
      FROM articles a LEFT JOIN mouvement_stocks m ON m.article_id = a.id GROUP BY a.id, a.stock_initial, a.stock_disponible) t;

-- Q03 Registre devenu négatif à un moment (ordre de la valorisation : date puis identifiant)
SELECT 'Q03 registre negatif dans le temps' AS controle, article_id, MIN(date_mouvement) AS premiere_date_negative, MIN(cumul) AS minimum_atteint, COUNT(*) AS mouvements_en_negatif
FROM (SELECT m.article_id, m.date_mouvement, a.stock_initial + SUM(CASE WHEN m.type='ENTREE' THEN m.quantite WHEN m.type IN ('SORTIE','REBUT') THEN -m.quantite ELSE 0 END)
             OVER (PARTITION BY m.article_id ORDER BY m.date_mouvement, m.id) AS cumul
      FROM mouvement_stocks m JOIN articles a ON a.id = m.article_id WHERE m.date_mouvement IS NOT NULL) t
WHERE cumul < 0 GROUP BY article_id ORDER BY article_id;

-- Q04 Stock initial et coût : paramétrage après le premier mouvement, coût à régulariser, journaux
SELECT 'Q04 stock initial apres mouvements' AS controle, a.id, a.code, a.libelle, a.stock_initial, a.cout_stock_initial, a.cout_stock_initial_fige_le, a.parametre_le, a.updated_at,
       f.premier_mouvement,
       (a.parametre_le > f.premier_mouvement) AS parametre_apres_premier_mouvement,
       (a.updated_at > f.premier_mouvement) AS fiche_modifiee_apres_premier_mouvement,
       (a.stock_initial > 0 AND a.cout_stock_initial_fige_le IS NULL) AS cout_a_regulariser,
       (SELECT COUNT(*) FROM regularisations_stock_initial r WHERE r.article_id = a.id) AS regularisations,
       (SELECT COUNT(*) FROM corrections_cout_stock_initial c WHERE c.article_id = a.id) AS corrections_cout
FROM articles a JOIN (SELECT article_id, MIN(created_at) premier_mouvement FROM mouvement_stocks GROUP BY article_id) f ON f.article_id = a.id
WHERE a.parametre_le > f.premier_mouvement OR (a.stock_initial > 0 AND a.cout_stock_initial_fige_le IS NULL)
   OR EXISTS (SELECT 1 FROM regularisations_stock_initial r WHERE r.article_id = a.id)
   OR EXISTS (SELECT 1 FROM corrections_cout_stock_initial c WHERE c.article_id = a.id)
ORDER BY a.id;

-- Q05 Mouvements datés dans le futur
SELECT 'Q05 mouvements futurs' AS controle, m.id, m.article_id, m.type, m.quantite, m.date_mouvement, m.created_at, m.source_type, m.reference_source
FROM mouvement_stocks m WHERE m.date_mouvement > CURDATE() ORDER BY m.date_mouvement, m.id;

-- Q06 Mouvements antidatés : date métier antérieure au jour de saisie
SELECT 'Q06 antidates' AS controle, m.id, m.article_id, m.type, m.quantite, m.date_mouvement, m.created_at,
       DATEDIFF(DATE(m.created_at), m.date_mouvement) AS jours_d_antidatage, m.source_type, m.reference_source
FROM mouvement_stocks m WHERE m.date_mouvement < DATE(m.created_at) ORDER BY jours_d_antidatage DESC, m.id;

-- Q07 Mouvements insérés avant un mouvement déjà enregistré (rupture de l'ordre chronologique : rétroactivité CMUP)
SELECT 'Q07 hors ordre' AS controle, id, article_id, type, quantite, date_mouvement, created_at, date_max_anterieure
FROM (SELECT m.*, MAX(m.date_mouvement) OVER (PARTITION BY m.article_id ORDER BY m.id ROWS BETWEEN UNBOUNDED PRECEDING AND 1 PRECEDING) AS date_max_anterieure
      FROM mouvement_stocks m WHERE m.date_mouvement IS NOT NULL) t
WHERE date_mouvement < date_max_anterieure ORDER BY article_id, id;

-- Q08 Réceptions antérieures à la date de la commande
SELECT 'Q08 reception avant commande' AS controle, m.id, m.article_id, m.quantite, m.date_mouvement, c.id AS commande_id, c.numero_bon_commande, c.date AS date_commande
FROM mouvement_stocks m JOIN commandes c ON m.source_type='COMMANDE' AND c.id = m.source_id
WHERE m.date_mouvement < c.date ORDER BY m.id;

-- Q09 Qualité des mouvements : sans date, entrée sans prix, quantité nulle ou négative, ajustement, origine absente
SELECT 'Q09 qualite' AS controle,
       SUM(date_mouvement IS NULL) AS sans_date,
       SUM(type='ENTREE' AND prix_unitaire IS NULL) AS entrees_sans_prix,
       SUM(type='ENTREE' AND prix_unitaire = 0) AS entrees_prix_zero,
       SUM(quantite = 0) AS quantite_nulle, SUM(quantite < 0) AS quantite_negative,
       SUM(type='AJUSTEMENT') AS ajustements,
       SUM(source_type IS NULL) AS sans_origine,
       SUM(source_type IS NULL AND type='SORTIE' AND motif LIKE 'Livraison demande N° %') AS anciennes_livraisons_non_rattachees,
       SUM(source_type IS NULL AND type='ENTREE' AND motif LIKE 'Réception commande N° %') AS anciennes_receptions_non_rattachees,
       SUM(date_mouvement < (SELECT DATE(a.created_at) FROM articles a WHERE a.id = mouvement_stocks.article_id)) AS avant_creation_article,
       COUNT(*) AS total
FROM mouvement_stocks;
SELECT 'Q09b detail' AS controle, id, article_id, type, quantite, prix_unitaire, date_mouvement, source_type, motif
FROM mouvement_stocks WHERE date_mouvement IS NULL OR (type='ENTREE' AND (prix_unitaire IS NULL OR prix_unitaire = 0)) OR quantite <= 0 OR type='AJUSTEMENT' ORDER BY id;

-- Q10 Origines orphelines (source supprimée)
SELECT 'Q10 origines orphelines' AS controle, m.id, m.source_type, m.source_id, m.reference_source
FROM mouvement_stocks m
WHERE (m.source_type='DEMANDE' AND NOT EXISTS (SELECT 1 FROM demandes d WHERE d.id = m.source_id))
   OR (m.source_type='COMMANDE' AND NOT EXISTS (SELECT 1 FROM commandes c WHERE c.id = m.source_id));

-- Q11 Demandes : livrées sans sortie, sorties sans livraison, quantités livrées ≠ quantités accordées
SELECT 'Q11 demandes/sorties' AS controle, d.id, d.numero, d.livraison, d.date_livraison, d.statut, l.a_livrer, COALESCE(s.sorties,0) AS sorties, COALESCE(s.nb,0) AS nb_mouvements,
       CASE WHEN d.livraison=1 AND l.a_livrer>0 AND COALESCE(s.nb,0)=0 THEN 'livree sans sortie'
            WHEN d.livraison=0 AND COALESCE(s.nb,0)>0 THEN 'sortie sans livraison'
            WHEN COALESCE(s.sorties,0) <> l.a_livrer AND COALESCE(s.nb,0)>0 THEN 'quantites differentes' END AS anomalie
FROM demandes d
JOIN (SELECT demande_id, SUM(GREATEST(COALESCE(quantite_accordee, quantite),0)) a_livrer FROM article_demande GROUP BY demande_id) l ON l.demande_id = d.id
LEFT JOIN (SELECT demande_id, SUM(quantite) sorties, COUNT(*) nb FROM (
              SELECT m.quantite, COALESCE(CASE WHEN m.source_type='DEMANDE' THEN m.source_id END,
                     CASE WHEN m.source_type IS NULL AND m.motif LIKE 'Livraison demande N° %' THEN CAST(SUBSTRING(m.motif, 21) AS UNSIGNED) END) AS demande_id
              FROM mouvement_stocks m WHERE m.type='SORTIE') x WHERE demande_id IS NOT NULL GROUP BY demande_id) s ON s.demande_id = d.id
HAVING anomalie IS NOT NULL ORDER BY d.id;

-- Q12 Commandes : entrées ≠ quantités livrées des lignes ; lignes incohérentes ; réceptions ≠ entrées
SELECT 'Q12 commandes/entrees' AS controle, ac.commande_id, ac.article_id, SUM(ac.quantite) quantite, SUM(ac.quantite_livree) livree, SUM(ac.quantite_restante) restante,
       COALESCE(MAX(e.entrees),0) entrees,
       CASE WHEN SUM(ac.quantite_livree) <> COALESCE(MAX(e.entrees),0) THEN 'entrees differentes des quantites livrees'
            WHEN SUM(ac.quantite_restante) < 0 THEN 'reste negatif'
            WHEN SUM(ac.quantite_livree) + SUM(ac.quantite_restante) <> SUM(ac.quantite) THEN 'livree + restante differente de commandee' END AS anomalie
FROM article_commande ac
LEFT JOIN (SELECT source_id commande_id, article_id, SUM(quantite) entrees FROM mouvement_stocks WHERE type='ENTREE' AND source_type='COMMANDE' GROUP BY source_id, article_id) e
       ON e.commande_id = ac.commande_id AND e.article_id = ac.article_id
GROUP BY ac.commande_id, ac.article_id HAVING anomalie IS NOT NULL ORDER BY ac.commande_id;
SELECT 'Q12b receptions/entrees' AS controle, r.commande_id, SUM(r.quantite_totale) recu_selon_receptions, COALESCE(MAX(e.entrees),0) entrees
FROM receptions_commandes r LEFT JOIN (SELECT source_id, SUM(quantite) entrees FROM mouvement_stocks WHERE type='ENTREE' AND source_type='COMMANDE' GROUP BY source_id) e ON e.source_id = r.commande_id
GROUP BY r.commande_id HAVING recu_selon_receptions <> entrees;

-- Q13 Signature P1-04 (ancienne règle : stock initial augmenté à la première réception)
SELECT 'Q13 signature P1-04' AS controle, a.id, a.code, a.libelle, a.stock_initial, m.quantite AS premiere_reception, m.date_mouvement
FROM articles a JOIN mouvement_stocks m ON m.id = (SELECT MIN(id) FROM mouvement_stocks WHERE article_id = a.id)
WHERE a.stock_initial > 0 AND m.type='ENTREE' AND m.motif LIKE 'Réception commande%' AND m.quantite = a.stock_initial;

-- Q14 Articles archivés avec du stock (projection)
SELECT 'Q14 archives avec stock' AS controle, a.id, a.code, a.libelle, a.stock_disponible FROM articles a WHERE a.archiver = 1 AND a.stock_disponible <> 0;

-- Q15 Doublons potentiels de sortie (même demande, même article, plus de sorties que de lignes)
SELECT 'Q15 doublons de sortie' AS controle, m.source_id AS demande_id, m.article_id, COUNT(*) nb_sorties, SUM(m.quantite) total,
       (SELECT COUNT(*) FROM article_demande ad WHERE ad.demande_id = m.source_id AND ad.article_id = m.article_id) AS nb_lignes
FROM mouvement_stocks m WHERE m.type='SORTIE' AND m.source_type='DEMANDE'
GROUP BY m.source_id, m.article_id HAVING nb_sorties > nb_lignes;

-- Q16 Protections en base présentes ?
SELECT 'Q16 declencheurs' AS controle, TRIGGER_NAME FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA = DATABASE();
ROLLBACK;
```

**Limites connues :**
- Q04 ne fournit que des indices : aucun historique du stock initial n'est conservé.
- Q12 ne rapproche que les entrées dont l'origine est renseignée. Les anciennes réceptions non rattachées sont comptées par Q09.
- Q11 reconnaît les anciennes livraisons par leur motif exact (`Livraison demande N° {id}`).
- Les résultats de Q06 sont normaux pour des reprises de saisie volontaires. C'est leur effet sur le CMUP (Q07) qui compte.

---

## Annexe B : reproductions (banc d'essai hors dépôt)

**Méthode :**
- un test PHPUnit **hors dépôt** (`/tmp/claude-0/s/990126568979/scratchpad/h1/VerifH1Test.php`) ;
- exécuté sur une **instance MariaDB 10.11 jetable**, démarrée sur le port 3307 avec son propre répertoire de données dans le dossier temporaire de la session, puis arrêtée ;
- base `gestok_h1_test` créée sur cette instance seulement ;
- la base `gestok_test`, le serveur local habituel, la configuration et `.env` n'ont pas été touchés ;
- chaque scénario passe par les vraies routes HTTP ou par les services, comme en production ;
- date d'exécution : 15-12-2026.

| # | Scénario | Résultat observé |
|---|---|---|
| R-01 | Création d'un article avec `stock_disponible = 40` | Accepté : stock initial 0, projection 40, 0 mouvement, registre 0 |
| R-02a | Paramétrage : `stock_disponible` 15 → 999 | « Stock paramétré avec succès » : projection 999, registre 15, 0 mouvement |
| R-02b | Paramétrage : `stock_disponible = −7` | Accepté : projection −7 |
| R-03 | Stock initial 10 → 50 après une entrée de 5 | Accepté. Registre 55, projection 15. État de janvier : début 10 → 50, fin 15 → 55 |
| R-04 | Paramétrage avec stock disponible vide | HTTP 500 |
| R-05 | Réception saisie le 15-12-2026, datée du 20-01-2026, 10 unités à 300, après une entrée de 10 à 100 le 10-01 et une sortie de 5 le 01-02 | Acceptée. Sortie du 01-02 : CMUP 100 → 200, valeur 500 → 1 000. CMUP au 31-01 : 100 → 200 |
| R-06a | Réception datée du 01-01-2020 pour une commande du 01-03-2026 | Acceptée |
| R-06b | Réception datée du 01-01-2099 | Acceptée. Comptée dans la projection ; CMUP du jour différent du CMUP en 2099 |
| R-06c | Rebut daté du 31-12-2099 | Accepté |
| R-06d | Rebut daté du 01-06-2019 (avant tout mouvement) | Accepté |
| R-07 | Rebut de 30 : registre 2, projection 100 | Accepté : registre −28, anomalie `stock_negatif` |
| R-08 | `Article::update(stock_disponible)` ; mouvement `SORTIE` sans origine ; `AJUSTEMENT` ; modification de la quantité et de la date d'un mouvement | Tous acceptés |
| R-08b | Suppression Eloquent d'un mouvement | Acceptée |
| R-09 | Régularisation d'un stock initial −4 → 0 | Registre 10, projection 6 : écart créé |
| R-10 | Correction du coût du stock initial 200 → 500 | Valeur d'une sortie passée : 800 → 2 000 |
| R-11 | Entrée, sortie et entrée le même jour | Ordre par identifiant, déterministe : CMUP avant la sortie = 100 |
| R-12 | Entrée sans date | Acceptée ; ignorée par le CMUP (`null`) ; comptée dans la somme brute (8) |
| R-13 | Entrée sans prix | CMUP non déterminable (`entree_sans_prix`), conformément à la règle |

Ce banc d'essai n'a pas vocation à rejoindre le dépôt. Il pourra inspirer les tests de H2 et H3.

---

## Annexe C : périmètre et garanties de cette mission

- **Fichiers créés dans le dépôt :** 1, ce rapport (`docs/RAPPORT_H1_DIAGNOSTIC_STOCK.md`).
- **Fichiers modifiés :** aucun. Code, migrations, vues, configuration et `.env` sont intacts.
- **Base de données :**
  - aucune écriture ;
  - lecture de `gestok_test` (vide) dans une transaction en lecture seule ;
  - aucun compte ni privilège créé sur le serveur existant ;
  - reproductions sur une instance jetable distincte.
- **Commandes interdites non exécutées :** `migrate` et ses variantes, seeders, commandes d'écriture `gestok:*`. Sur l'instance jetable, les migrations ont été appliquées par le mécanisme `RefreshDatabase` des tests, jamais sur une base existante.
- **Git :** aucun commit, aucun push.

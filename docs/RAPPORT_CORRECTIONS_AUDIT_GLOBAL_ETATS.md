# GESTOK — Corrections issues de l'audit global des états

**Référence :** `docs/AUDIT_GLOBAL_ETATS_GESTOK.md` (anomalies A-01 à A-12) et décisions 1 à 4 validées.
**Branche :** `feature/etats-stock-cmup`, sur le commit `be4331d`. **Aucun commit, push, fusion ni déploiement.**
**Cadre :** base `gestok_test` uniquement, données fictives. Aucune donnée de production lue ni modifiée ; aucune migration ni aucun seeder lancé hors de `gestok_test`.

---

## 1. Décision 1 — Stock initial négatif

### 1.1 Nouvelle saisie interdite à tous les niveaux

| Niveau | Mise en œuvre | Fichier |
|---|---|---|
| Formulaire | Champ « Stock initial » de la fenêtre « Stock » borné à `min="0"`. Pour un article déjà négatif, la borne s'adapte à sa valeur actuelle : ses autres champs restent modifiables sans nouvelle saisie négative. | `resources/views/articles/index.blade.php` |
| Validation serveur | Fenêtre « Stock » : refus de toute valeur négative différente de la valeur actuelle. Un stock négatif existant ne se corrige que par la régularisation tracée. Messages d'erreur en français. | `app/Http/Controllers/ArticleController.php` (`update`) |
| Traitements métier, imports, commandes | Garde du modèle `Article` (événement `saving`) : toute écriture d'un stock initial négatif est refusée (`ValidationException`). Toute modification d'un stock initial déjà négatif aussi, hors régularisation. Cela couvre tout traitement ou import futur. **Il n'existe pas d'import d'articles** (le seul import concerne les utilisateurs). | `app/Models/Article.php` |

Les valeurs positives ou nulles se saisissent comme avant : aucune règle métier existante n'est modifiée.

### 1.2 Articles existants à stock initial négatif

- **Aucune donnée supprimée, aucune quantité modifiée automatiquement.** Les quantités des états restent calculées selon la règle existante (stock initial + entrées − sorties).
- **Aucun coût ni valeur inventés :** le stock initial négatif n'a pas de coût. Le CMUP reste « non déterminable » tant que ce stock n'est pas compensé par une entrée, avec la nouvelle cause `stock_initial_negatif`. La note « Limites des données » le signale : « Stock initial négatif à régulariser… ».
- **Plus aucun plantage :** voir 2.1.
- **Identification :**

  ```bash
  php artisan gestok:stock:stocks-initiaux-negatifs --csv=fichier.csv
  ```

  Commande en lecture seule. La fiche article affiche aussi un badge « Négatif : -N ».
- **Régularisation explicite, justifiée et tracée :**
  - nouvelle quantité positive ou nulle ;
  - motif obligatoire (10 caractères au moins) ;
  - permission de correction exceptionnelle du stock initial (`corriger-cout-stock-initial`, SuperAdmin) ;
  - journal en ajout seul `regularisations_stock_initial` (ancienne et nouvelle quantité, motif, origine, auteur, date) ;
  - à l'écran (formulaire de la fiche article, route `articles.stock_initial.regulariser`) ou par commande : `--article --stock --motif --par --confirmer` (sans `--confirmer`, simple simulation).
- La régularisation **ne modifie ni le stock disponible, ni les mouvements, ni le coût**. Si le stock initial devient positif sur un article qui a déjà des mouvements, son coût passe « à régulariser » et se corrige par la voie prévue (aucun coût deviné).

Nouveaux éléments :
- migration additive `2026_12_13_000001_tracer_les_regularisations_du_stock_initial` (création de table uniquement) ;
- `app/Models/RegularisationStockInitial.php` ;
- `app/Stock/RegularisationStockInitial.php` ;
- `app/Console/Commands/StocksInitiauxNegatifs.php` ;
- action `CoutStockInitialController::regulariserStockInitial` ;
- section de la vue partielle de la fiche article.

## 2. Décision 2 — Corrections techniques

| # | Anomalie | Correction | Fichier |
|---|---|---|---|
| 1 | **A-03** : plantage `foreach() argument must be of type array|object, null given` | Chronologie « sans stock initial » construite pour tout stock initial non nul (négatif compris) ; parcours protégé (`?? []`) dans `etatA()` et `etatAuMoment()` ; ouverture négative sans coût, cause `stock_initial_negatif`, anomalie signalée | `app/Etats/Valorisation.php` |
| 2 | **A-01, A-04, A-05** : base non migrée invisible | `gestok:verifier-prerequis` liste les migrations en attente, en lecture seule (aucune n'est lancée), avec un code retour non nul. Il signale aussi une table des migrations illisible. | `app/Console/Commands/VerifierPrerequis.php` |
| 3 | **A-08** : erreur HTTP 500 brute sur 3 exports Excel | Stock par article, demandes validées et demandes par service passent par `produireEtat` : exception journalisée, message standard, retour à l'écran. **Données, colonnes et téléchargement inchangés**, y compris sans donnée. | `app/Http/Controllers/Etats/EtatArticleController.php`, `EtatDemandeController.php` |
| 4 | **A-09** : « 865 000 * » sur deux lignes | Cellules de total du PDF valorisé en `nowrap` (classe existante), sans autre changement de présentation | `resources/views/etats/stocks/etat_valorise.blade.php` |
| 5 | **A-10** : « — » sans explication | Cause `article_cree_apres` lorsque l'article n'existait pas encore à la date de l'opération. Note : « Article créé après la date de l'opération : son stock initial n'est pas compté à cette date (CMUP non déterminable) » | `app/Etats/Valorisation.php` |

## 3. Décision 3 — Prérequis de déploiement

Procédure documentée dans **`docs/PROCEDURE_MISE_A_JOUR_GESTOK.md`** :
1. extension `intl` en ligne de commande **et** sur le serveur web (`php -m`, `php --ini`, `phpinfo()`, redémarrage) ;
2. statut des migrations (`migrate:status`, `gestok:verifier-prerequis`) ;
3. `composer install` ;
4. sauvegarde vérifiée, validation de l'environnement, puis migrations ;
5. seeder des rôles et remise à zéro du cache des permissions ;
6. nettoyage des caches (`optimize:clear`, OPcache) ;
7. contrôles de données en lecture seule (coûts initiaux, stocks initiaux négatifs) ;
8. vérification fonctionnelle et lecture du journal en cas d'erreur.

La procédure rappelle qu'aucune migration, aucun seeder et aucune régularisation ne se lancent en production sans autorisation explicite.

## 4. Décision 4 — Tests

### 4.1 Tests automatisés

Nouveau fichier `tests/Feature/Etats/CorrectionsAuditGlobalTest.php`, 8 tests, 86 assertions :

| Test | Vérifie |
|---|---|
| stock initial négatif existant sans plantage | articles à stock initial positif (100 × 150 = 15 000), nul (10 × 1 000) et négatif dans les mêmes états ; quantité négative inchangée ; valeur non inventée ; note ; 5 états de stock en PDF et Excel |
| demandes avec article négatif ou créé après la livraison | aucune erreur ; cause et note « article créé après » ; PDF et Excel |
| saisie négative refusée | formulaire (`min="0"`), validation serveur, article déjà négatif modifiable sur ses autres champs, correction ordinaire refusée, garde du modèle |
| régularisation tracée | refus sans permission, sans motif ou avec une valeur négative ; état ; commande (simulation, refus, enregistrement) ; journal ; aucun mouvement créé ; coût non inventé ; journal en ajout seul |
| fiche article | badge et formulaire selon la permission |
| migrations en attente | détectées, code retour non nul |
| exports Excel hors menu | panne simulée : message standard, aucune erreur 500 |
| totaux du valorisé | cellules `nowrap` |

### 4.2 Résultats

| Exécution | Tests | Réussis | Échecs | Assertions |
|---|---|---|---|---|
| Tests ciblés : états, visionneuse, stock, articles, correctifs | 397 | 397 | 0 | 4 010 |
| **Suite complète (unitaires et fonctionnels)** | **919** | **917** | **2** | **6 539** |
| Référence avant ces corrections | 911 | 909 | 2 | 6 453 |

- Les 2 échecs sont les **échecs historiques inchangés** : `AuthenticationTest::test_users_can_logout` et `ExampleTest`.
- 919 = 911 + 8 nouveaux ; 6 539 = 6 453 + 86.
- Aucun test existant modifié, supprimé ou désactivé.

### 4.3 Banc HTTP (environnement local réel)

- **10 états** en PDF (écran et visionneuse) et en Excel, **24 exports de listes**, **7 rôles**, avec 4 à 5 jeux de paramètres. Données : stocks initiaux positifs, nuls et **négatifs**, article à coût initial à régulariser, cas atypiques de l'audit. **889 requêtes.**
- **Aucune erreur journalisée.**
- Résultats **identiques, requête par requête**, au passage nominal de l'audit (0 différence) : droits et comportements inchangés.
- Cohérence PDF/Excel : totaux généraux et nombre de lignes identiques pour les 6 états contrôlés.
- L'équilibre « début + entrées − sorties = fin » du valorisé reste exact quand tous les montants sont déterminables. En présence d'un stock initial négatif, la valeur de début n'est volontairement pas calculée. Les totaux sont alors marqués partiels (« * ») et l'écart correspond exactement à la quantité négative non valorisée (essai : −4 × 2 500 = 10 000).

## 5. Fichiers

- **Modifiés (11) :** `VerifierPrerequis.php`, `Valorisation.php`, `ArticleController.php`, `CoutStockInitialController.php`, `EtatArticleController.php`, `EtatDemandeController.php`, `Article.php`, `articles/index.blade.php`, `articles/partials/cout_stock_initial.blade.php`, `etats/stocks/etat_valorise.blade.php`, `routes/web.php`.
- **Nouveaux :**
  - `StocksInitiauxNegatifs.php` (commande) ;
  - `RegularisationStockInitial.php` (modèle et service) ;
  - la migration ;
  - `CorrectionsAuditGlobalTest.php` ;
  - `docs/PROCEDURE_MISE_A_JOUR_GESTOK.md`, `docs/AUDIT_GLOBAL_ETATS_GESTOK.md`, ce rapport.

## 6. Limites restantes

1. **Stock disponible modifié sans mouvement** (fenêtre « Stock ») : limite connue, **non traitée** dans cette livraison. Les états ne voient pas ces écarts.
2. **Gros volumes en PDF** (DomPDF) : limite préexistante, inchangée (environ 1 500 lignes avec 512 Mo de mémoire). Pour les gros volumes, utiliser l'Excel ou augmenter `memory_limit`.
3. **Environnement du poste où les erreurs sont apparues :** la cause exacte doit être confirmée par son journal Laravel (`intl`, migrations, ou donnée négative). Après application de la procédure, ces trois causes sont soit corrigées (donnée négative), soit détectées explicitement (`gestok:verifier-prerequis`).
4. **Régularisations :** à réaliser par un SuperAdmin, sur pièces justificatives (coûts initiaux et stocks initiaux négatifs). Aucune n'a été faite automatiquement.
5. Les articles archivés restent inclus dans les états de stock (règle existante, A-12).

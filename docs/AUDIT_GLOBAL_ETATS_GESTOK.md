# GESTOK — Audit global de la génération des états après intégration CMUP

**Version auditée :** branche `feature/etats-stock-cmup`, commit `be4331d`.
**Cadre :**
- environnement local uniquement, base `gestok_test`, données fictives ;
- aucune donnée de production lue ni modifiée ;
- **aucune correction effectuée**, aucun commit, push, fusion ni déploiement.

> **Suite donnée :** le plan de correction a été validé et appliqué. Voir `docs/RAPPORT_CORRECTIONS_AUDIT_GLOBAL_ETATS.md` (corrections et tests) et `docs/PROCEDURE_MISE_A_JOUR_GESTOK.md` (procédure après mise à jour).

**Méthode :** banc d'essai HTTP exécuté dans l'environnement **local réel** (`APP_ENV=local`, fichier `.env`, sessions, jeton CSRF, chiffrement des cookies, journal `storage/logs/laravel.log`), et non dans l'environnement de test. Chaque route d'état et d'export est appelée :
- pour 7 rôles ;
- avec plusieurs jeux de paramètres : période avec données, période sans donnée, journée unique, critères invalides, filtres agence, département et article ;
- pour les PDF, en mode écran et en mode visionneuse.

Les exceptions réelles sont relevées dans le journal Laravel. Le banc a été rejoué dans 6 scénarios d'environnement (section E). Scripts et résultats bruts sont conservés hors du dépôt (dossier de travail `audit/`).

---

## Synthèse

1. **Dans un environnement à jour, les 10 états fonctionnent, en PDF comme en Excel** : migrations appliquées, extension `intl` présente, données courantes. C'est le cas pour tous les rôles autorisés, et les droits sont conformes à `App\Autorisations\Capacites`. Totaux et nombre de lignes concordent entre PDF et Excel.
2. **Le message « Une erreur technique est survenue pendant la génération de l'état… » a été reproduit à l'identique par trois causes distinctes**, toutes rendues bloquantes par la livraison CMUP :

   | Cause | États en erreur | Message réel du journal |
   |---|---|---|
   | **Migrations antérieures non appliquées** sur la base (origine des mouvements, journal des demandes) | demandes par agence, demandes par département (PDF et Excel) | `SQLSTATE[42S22]: Column not found: 1054 Unknown column 'source_type' in 'WHERE'` |
   | **Extension PHP `intl` absente** (fréquent sous XAMPP/WAMP, où elle est désactivée par défaut) | 8 états sur 10 : stocks en quantité, valorisé, entrées, sorties, **stock final**, **demandes par agence**, **demandes par département**, stock par article | `Class "Collator" not found`, ou le message explicite de `Classement` (« l'extension PHP « intl » est requise… ») |
   | **Article avec un stock initial négatif** (saisie possible dans la fenêtre « Stock ») | **stock final**, stock valorisé (PDF et Excel) | `foreach() argument must be of type array|object, null given` (`app/Etats/Valorisation.php:197`) |

3. **Les trois états signalés correspondent exactement :**
   - soit à la cause « `intl` absente », qui touche aussi les autres états de stock et le stock par article, probablement non essayés ;
   - soit à la combinaison « migrations non appliquées » (demandes) + « stock initial négatif » (stock final).

   **La cause réelle se lit dans `storage/logs/laravel.log` du poste concerné** (procédure en section D.0) : chaque erreur technique y est journalisée avec son exception exacte (`report($e)`, `GenereEtats::produireEtat`).
4. Deux autres conséquences de déploiement, hors états, sont **bloquantes** si la migration CMUP n'est pas appliquée : le premier mouvement de stock d'un article échoue (A-04), et les états affichent à tort « — » (A-05).
5. Les états non concernés par le CMUP (demandes validées, demandes par service, exports de listes) ne sont pas altérés.

---

## A. Inventaire

### A.1 États (écran « États », `can:voir-etats`)

| # | État | Route PDF (GET) | Route Excel | Contrôleur | Vue PDF | Classe Excel | Menu |
|---|---|---|---|---|---|---|---|
| 1 | Stocks en quantité | `etats.stocks.pdf` | `etats.stocks.excel` (POST) | `EtatStockController` | `etats.stocks.etat_periode` | `EtatStockExport` | oui |
| 2 | Stock valorisé | `etats.stocks_valorises.pdf` | `etats.stocks_valorises.excel` (POST) | idem | `etats.stocks.etat_valorise` | `EtatStockValoriseExport` | oui |
| 3 | Entrées de stock | `etats.entrees_stock.pdf` | `etats.entrees_stock.excel` (POST) | `Etats\EtatMouvementStockController` | `etats.stocks.entrees_stock` | `EtatEntreeStockExport` | oui |
| 4 | Sorties de stock (filtre article) | `etats.sorties_stock.pdf` | `etats.sorties_stock.excel` (POST) | idem | `etats.stocks.sorties_stock` | `EtatSortieStockExport` | oui |
| 5 | Stock final | `etats.stock_final.pdf` | `etats.stock_final.excel` (POST) | idem | `etats.stocks.stock_final` | `EtatStockFinalExport` | oui |
| 6 | Demandes par agence (filtre agence) | `etats.demandes.par_agence.pdf` | `etats.demandes.par_agence.excel` (GET) | `Etats\EtatDemandeController` | `etats.demandes.demandes_par_agence` | `DemandesParAgenceExport` | oui |
| 7 | Demandes par département (filtre) | `etats.demandes.par_departement.pdf` (GET/POST) | `etats.demandes.par_departement.excel` (GET) | idem | `etats.demandes.demandes_par_departement` | `DemandesParDepartementExport` | oui |
| 8 | Demandes validées | `etats.demandes.validees.pdf` | `etats.demandes.validees.excel` | idem | `etats.demandes.demandes_validees` | `DemandesValideesExport` | non (lien en commentaire) |
| 9 | Demandes par service | `etats.demandes.par_service.pdf` | `etats.demandes.par_service.excel` | idem | `etats.demandes.demandes_par_service` | `DemandesParServiceExport` | non |
| 10 | Stock par article | `etats.articles.stock_par_article.pdf` | `etats.articles.stock_par_article.excel` | `Etats\EtatArticleController` | `etats.articles.stock_par_article` | `StockParArticleExport` | non (menu en commentaire) |

**Services communs** :
- `app/Etats/` : `Valorisation` (CMUP), `EtatsStock`, `EtatsDemandes`, `EtatsArticles`, `Classement` (extension `intl`), `Presentation`, `FormatEtat` ;
- `app/Exports/Etats/FeuilleEtat.php` et `FeuilleDemandes.php` (Excel) ;
- vues partielles `resources/views/etats/pdf/*` ;
- trait `Etats\GenereEtats` (validation, « aucune donnée », erreur technique, PDF) ;
- `App\Pdf\ReponsePdf` (visionneuse).

**Écrans liés :**
- `etats.index` (écran des états, fenêtres `etats/modals/*`) ;
- `etats.stocks.index` ;
- **états de commandes : aucun.** Le menu `resources/views/etats/commandes/menu.blade.php` est un fichier vide ; seules existent les listes exportables (A.2).

### A.2 Exports de listes (hors écran des états, Excel et CSV)

agences (`gerer-agence`), articles (`gerer-stock`), articles des commandes (`voir-commandes`), articles des demandes (`exporter-demandes`), catégories (`gerer-stock`), commandes (`voir-commandes`), demandes (`exporter-demandes`), départements (`gerer-departement`), fournisseurs (`gerer-fournisseurs`), services (`gerer-service`), types d'articles (`gerer-stock`), utilisateurs (autorisation dans le contrôleur : `viewAny`).

Classes `app/Exports/*.php`, **non modifiées par la livraison CMUP**.

### A.3 Commandes Artisan liées

`gestok:stock:couts-initiaux` (état et régularisation des coûts initiaux), `gestok:verifier-prerequis` (extensions PHP), `gestok:stock:diagnostic-p104` (préexistante).

---

## B. Résultats des tests

### B.1 Environnement à jour (scénario nominal)

Base : toutes migrations appliquées, `intl` présente. Données : jeu de démonstration et données atypiques (article à régulariser, article sans date de création, mouvement sans date, ajustement, entrée sans prix, sortie de quantité nulle, article archivé, libellés très longs, prix décimaux, demandeur sans agence ni département, quantité accordée vide, livraison sans date, demande clôturée sans ligne). 889 requêtes.

| # | État | PDF | Excel | Données | Calculs | Observations |
|---|---|---|---|---|---|---|
| 1 | Stocks en quantité | fonctionnel | fonctionnel | exactes | exacts | « aucune donnée » non déclenché sur une période ancienne si un stock existe (règle existante) |
| 2 | Stock valorisé | fonctionnel | fonctionnel | exactes | exacts, équilibre début + entrées − sorties = fin vérifié | astérisque des totaux partiels renvoyé à la ligne (A-09) |
| 3 | Entrées | fonctionnel | fonctionnel | exactes (entrée sans prix conservée) | exacts | — |
| 4 | Sorties | fonctionnel | fonctionnel | exactes, filtre article correct | exacts | sorties et rebuts non distingués (préexistant) |
| 5 | Stock final | fonctionnel | fonctionnel | exactes | exacts | — |
| 6 | Demandes par agence | fonctionnel | fonctionnel | exactes, « SANS AGENCE » en dernier, accordé vide = cellule vide | exacts | ligne d'un article créé après la livraison : « — » sans explication (A-10) |
| 7 | Demandes par département | fonctionnel | fonctionnel | exactes | exacts | idem A-10 |
| 8 | Demandes validées | fonctionnel | fonctionnel | exactes | sans objet | — |
| 9 | Demandes par service | fonctionnel | fonctionnel | exactes | sans objet | — |
| 10 | Stock par article | fonctionnel | fonctionnel | exactes (désignation renseignée) | sans objet | — |
| — | Exports de listes (12 × 2) | sans objet | fonctionnels | — | — | non modifiés par la livraison |

Cohérence PDF/Excel (contrôle automatique) :
- **TOTAL GÉNÉRAL identique :** stock final 979 790 ; entrées 870 000 ; sorties 331 717 ; demandes par agence et par département 257 167 ; valorisé 446 507 / 865 000 / 331 717 / 979 790.
- **Même nombre de lignes de détail :** 14 / 11 / 15 / 14 / 14.

Comportements vérifiés pour chaque état :
- période sans donnée : message « Aucune donnée disponible… », retour à l'écran, ou code 422 avec la visionneuse ;
- critères invalides : retour avec erreurs, ou code 422 ;
- journée unique ;
- filtres agence, département et article.

**Droits** : matrice obtenue identique à `Capacites`.

| Rôle | États (10) | Exports de listes |
|---|---|---|
| Gestionnaire | autorisé | articles, catégories, types, fournisseurs, commandes, demandes |
| SuperAdmin | autorisé | tous |
| ValidateurDemande | autorisé | aucun |
| Consultant | autorisé (consultation) | commandes |
| Admin | refusé | agences, départements, services, utilisateurs, demandes |
| ValidateurCommande | refusé | commandes |
| Demandeur | refusé | aucun |

Toutes ces règles sont préexistantes, non modifiées par la livraison.

### B.2 Résultats par scénario d'environnement

| Scénario | États en échec | Autres effets |
|---|---|---|
| S0 nominal | aucun | — |
| S1 migration CMUP `2026_12_12_000001` non appliquée | aucune erreur | **résultats faux** : CMUP et valeurs « — » pour tout article avec stock initial (A-05) ; **premier mouvement de stock d'un article en échec** (A-04) |
| S2 base au niveau de `develop` (17 migrations en attente) | **demandes par agence, demandes par département** (PDF, visionneuse et Excel, tous jeux de paramètres) | écran des états et export des agences en erreur HTTP 500 (table `interims_validation` absente) |
| S3 extension `intl` indisponible | **8 états** : 1 à 7 et 10 | Excel du stock par article : HTTP 500 brut, sans message (A-08) |
| S4 article avec stock initial négatif | **stock final, stock valorisé** (PDF et Excel) | — |
| S5 permission `corriger-cout-stock-initial` non créée (seeder non relancé) | aucun | formulaire de correction masqué au SuperAdmin ; permissions en cache jusqu'à 24 h (A-07) |
| S6 cache de routes antérieur à la livraison | aucun | **fiche article du SuperAdmin en erreur HTTP 500** (A-06) |
| Volume : 1 515 articles, 60 000 mouvements | stock final PDF : 13 s et 480 Mo ; valorisé PDF : mémoire épuisée au-delà de 512 Mo (erreur fatale, pas le message) | **identique avec le code d'origine** (14 s et 464 Mo ; même épuisement) : limite préexistante de DomPDF (A-11) |

Contrôles complémentaires :
- compatibilité PHP 8.1 : aucune construction réservée à PHP 8.2 ou 8.3 ;
- chargement des classes : pas de « classmap autoritaire », donc les nouvelles classes sont trouvées sans `composer dump-autoload` ;
- vues compilées : recompilées automatiquement après un `git pull` ;
- aucun code dépendant de l'environnement (`APP_ENV`).

---

## C. Anomalies

| ID | Gravité | État(s) | Cause technique exacte | Fichier : ligne | Message réel | Impact | Origine |
|---|---|---|---|---|---|---|---|
| **A-01** | **Bloquante** (si base non migrée) | Demandes par agence et par département | La valorisation des demandes lit `mouvement_stocks.source_type` (sorties d'origine DEMANDE) et `historique_demandes` (instant de livraison). Ces colonnes et tables viennent des migrations `2026_11_29_000006` et `2026_11_29_000001`, absentes d'une base non migrée. | `app/Etats/EtatsDemandes.php:54` et `:63` | `SQLSTATE[42S22]: Column not found: 1054 Unknown column 'source_type' in 'WHERE' (SQL: select * from mouvement_stocks where source_type = DEMANDE …)` | Erreur technique sur ces deux états, quel que soit le format | **Régression CMUP** : l'ancien code n'utilisait pas ces colonnes. Elles sont cependant déjà exigées par la livraison et le journal des demandes. |
| **A-02** | **Bloquante** (si `intl` absente) | États 1 à 7 et 10 | Le classement utilise `Collator` (extension `intl`) ; sans elle, exception. Les états 8 et 9 ne trient pas avec `Classement`. | `app/Etats/Classement.php:31-36` | `Class "Collator" not found` (sans `intl`), ou « GESTOK : l'extension PHP « intl » est requise… » | Erreur technique sur 8 états | **Régression CMUP** (nouvelle dépendance). `composer install` refuse désormais de s'exécuter sans `intl`. |
| **A-03** | **Majeure** | Stock final, stock valorisé ; demandes (repli, cas limite) | Pour un article de stock initial **négatif**, la chronologie « sans stock initial » n'est pas construite (`'sans' => null` si stock initial ≤ 0), mais `etatA()` et `etatAuMoment()` la parcourent quand le stock initial n'est pas compté. `foreach` sur `null` produit un avertissement, converti en exception par Laravel. La fenêtre « Stock » accepte un stock initial négatif (aucune validation). | `app/Etats/Valorisation.php:197` et `:229` (construction : `:116`) ; saisie : `app/Http/Controllers/ArticleController.php:129` | `foreach() argument must be of type array|object, null given` (ErrorException) | Erreur technique sur le stock final et le valorisé dès qu'un article a un stock initial négatif | **Régression CMUP** (l'ancien code ne plantait pas). Saisie non validée : préexistante. |
| **A-04** | **Bloquante** (si migration CMUP non appliquée) | Hors états : réception de commande, livraison, mise au rebut | Le premier mouvement d'un article fige son coût initial (`UPDATE articles SET cout_stock_initial…`) ; sans la migration, la colonne n'existe pas. | `app/Models/MouvementStock.php:41`, `app/Stock/CoutStockInitial.php:104` | `SQLSTATE[42S22]: Unknown column 'cout_stock_initial_fige_le' in 'WHERE'` | Opération de stock refusée (transaction annulée) pour tout article avec stock initial n'ayant encore aucun mouvement | **Régression CMUP** (couplage déploiement / migration) |
| **A-05** | **Majeure** (si migration CMUP non appliquée) | États 2, 4, 5, 6, 7, fiche article | Sans les colonnes, `cout_stock_initial_fige_le` vaut `null`. Tout article avec stock initial et mouvements est alors classé « à régulariser ». | `app/Stock/CoutStockInitial.php:62` | aucune erreur : CMUP et valeur « — », totaux partiels | **Résultats faux sans message d'erreur** | **Régression CMUP** |
| **A-06** | Moyenne | Fiche article (SuperAdmin), hors états | Cache de routes (`php artisan route:cache`) antérieur à la livraison : la nouvelle route de correction n'existe pas. | `resources/views/articles/partials/cout_stock_initial.blade.php:33` | `Route [articles.cout_stock_initial.corriger] not defined.` | Erreur HTTP 500 sur la fiche article pour le SuperAdmin | Déploiement (cache non vidé) |
| **A-07** | Mineure | Fiche article (SuperAdmin) | Permission créée par le seeder, non rejoué ; cache des permissions Spatie conservé jusqu'à 24 h. | `database/seeders/RolesAndPermissionsSeeder.php` | aucun | Correction exceptionnelle indisponible jusqu'au seeder et à la remise à zéro du cache | Déploiement |
| **A-08** | Moyenne | Excel du stock par article, des demandes validées, des demandes par service | Ces routes appellent `Excel::download` directement, sans `produireEtat` : une exception n'est ni présentée par le message habituel ni ramenée à l'écran. | `app/Http/Controllers/Etats/EtatArticleController.php:29`, `EtatDemandeController.php:147` et `:169` | page d'erreur HTTP 500 | Erreur brute au lieu du message standard | Préexistante (mise en évidence par A-02) |
| **A-09** | Mineure | Stock valorisé (PDF) | Colonnes de valeur étroites : « 865 000 * » passe sur deux lignes. | `resources/views/etats/stocks/etat_valorise.blade.php:72` et `:85` | aucun | Lisibilité des totaux partiels | Régression CMUP (marque « * » nouvelle) |
| **A-10** | Mineure | Demandes par agence et par département | Livraison sans sortie rattachée, pour un article dont la date de création est postérieure à la livraison : le stock initial n'est pas compté (règle des états), CMUP `null` **sans cause**, donc « — » sans explication dans la note. | `app/Etats/Valorisation.php:187-200` (cause nulle), `app/Etats/EtatsDemandes.php:147` | aucun | Valeur non déterminable non expliquée | Régression CMUP (cas limite de données) |
| **A-11** | Moyenne (risque) | États PDF volumineux (valorisé, stock final) | DomPDF : environ 0,3 Mo par ligne de tableau. Le calcul CMUP charge aussi les mouvements en mémoire (160 Mo pour 60 000 mouvements). | `vendor/dompdf` (`Css/Style.php`) ; `app/Etats/Valorisation.php` (`chargerMouvements`) | `Allowed memory size of 536870912 bytes exhausted` (erreur fatale) | Génération impossible au-delà d'environ 1 500 lignes avec 512 Mo | **Préexistante** (mêmes mesures avec le code d'origine) ; empreinte de calcul nouvelle mais secondaire |
| **A-12** | Information | États de stock | Les articles archivés sont inclus (`Article::all()` d'origine conservé). | `app/Etats/EtatsStock.php:35` | — | Règle existante à confirmer | Préexistante |

---

## D. Plan de correction (proposé, non appliqué)

### D.0 Diagnostic à faire sur le poste où les erreurs apparaissent (avant toute correction)

```bash
tail -n 200 storage/logs/laravel.log
```

```bash
php artisan migrate:status
```

```bash
php -m
```

```bash
php artisan gestok:verifier-prerequis
```

La dernière ligne `local.ERROR` du journal indique la cause :
- `Unknown column 'source_type'` ou `historique_demandes` : A-01 ;
- `Collator` ou « intl » : A-02 ;
- `foreach() argument must be of type array|object, null given` : A-03 ;
- `cout_stock_initial` : A-04.

Pour A-03, repérer les données concernées :

```bash
php artisan tinker --execute="echo App\Models\Article::where('stock_initial','<',0)->count();"
```

### D.1 Priorité 1 — Remise en état de l'environnement (aucun changement de code)

Causes communes : A-01, A-02, A-04, A-05, A-06, A-07.
1. Activer l'extension `intl` dans le `php.ini` utilisé par le serveur web **et** par la ligne de commande, puis redémarrer le serveur. Contrôler avec `php artisan gestok:verifier-prerequis`.
2. Appliquer les migrations en attente (toutes additives) : `php artisan migrate`.
3. Rejouer le seeder des rôles : `php artisan db:seed --class=RolesAndPermissionsSeeder` (idempotent), puis `php artisan permission:cache-reset`.
4. Vider les caches : `php artisan optimize:clear`.
5. Rejouer `composer install`, qui échoue désormais explicitement si `intl` manque.

### D.2 Priorité 2 — Corrections de code minimales

| Ordre | Anomalie | Correction proposée |
|---|---|---|
| 1 | **A-03** | `Valorisation::valoriser()` : construire la chronologie « sans stock initial » dès que le stock initial est non nul (`!== 0`), et non seulement quand il est positif ; dans `etatA()` et `etatAuMoment()`, parcourir `?? []`. Ajouter un test avec un stock initial négatif. En option, à décider car c'est une règle métier : refuser un stock initial négatif dans la fenêtre « Stock » (`min:0`). |
| 2 | **A-01, A-04, A-05** | Garde explicite de schéma : étendre `gestok:verifier-prerequis` pour signaler les migrations en attente (code retour non nul), et documenter « `php artisan migrate` obligatoire » dans la procédure de mise à jour. Pas de contournement silencieux : une base non migrée doit rester visible, pas masquée. |
| 3 | **A-08** | Faire passer les trois exports Excel restants par `produireEtat` (journalisation et message standard), sans changer leurs données ni leurs colonnes (tests existants). |
| 4 | **A-10** | Lorsque le stock initial n'est pas compté à la date de livraison, porter une cause (« article créé après la livraison ») pour que la note l'explique. |
| 5 | **A-09** | Empêcher le renvoi à la ligne des totaux du valorisé (`white-space: nowrap` sur les cellules de total), sans autre changement de présentation. |
| 6 | **A-11** | Hors périmètre immédiat : documenter la limite. Pistes : demander un `memory_limit` d'au moins 512 Mo, proposer l'Excel pour les gros volumes, ou paginer. Décision à prendre. |

### D.3 Priorité 3 — Procédure de mise à jour (documentation)

Une checklist de mise à jour après `git pull` :
1. `composer install` ;
2. `php artisan migrate` ;
3. seeder des rôles ;
4. `php artisan optimize:clear` ;
5. `php artisan permission:cache-reset` ;
6. `php artisan gestok:verifier-prerequis` ;
7. `php artisan gestok:stock:couts-initiaux`.

---

## E. Couverture des tests

| Test | Résultat |
|---|---|
| Banc HTTP, scénario nominal, 7 rôles : 21 routes d'états + 24 exports de listes, 4 à 5 jeux de paramètres, modes écran et visionneuse (889 requêtes) | aucune erreur ; droits conformes |
| Banc HTTP, scénarios S1 à S4 et S6 (Gestionnaire et SuperAdmin, 254 requêtes chacun) | résultats en B.2 ; messages réels relevés dans le journal |
| S5 : permission absente | vérifié (formulaire masqué, aucune erreur) |
| Cohérence PDF/Excel (totaux, nombre de lignes) sur 6 états | identiques |
| Volume : 1 515 articles, 60 000 mouvements, comparé au code d'origine | limite préexistante confirmée |
| Compatibilité PHP 8.1, chargement des classes, code dépendant de l'environnement | conformes |
| Tests automatisés : `tests/Feature/Etats` et `tests/Feature/Visionneuse` | **74 réussis** |
| Suite complète (dernière exécution, sur ce commit) | **911 tests : 909 réussis, 2 échecs historiques** (`AuthenticationTest::test_users_can_logout`, `ExampleTest`) |

**Restant à vérifier :**
- **Le journal Laravel du poste où les erreurs sont apparues** : indispensable pour confirmer laquelle des causes A-01, A-02 ou A-03 s'applique (D.0).
- Les données réelles : présence d'articles à stock initial négatif, volume d'articles et de mouvements.
- L'environnement réel : version de PHP et `php.ini` (CLI et web), `memory_limit`, état des migrations, caches.
- Le rendu dans un navigateur réel de la visionneuse PDF (le banc vérifie les réponses du serveur, pas l'affichage côté client).

**État du dépôt :** seul ce rapport a été ajouté (non suivi). Aucun fichier de code modifié. La base `gestok_test` a été restaurée avec toutes ses migrations et le jeu de démonstration.

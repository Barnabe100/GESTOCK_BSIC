# GESTOK : H2c-7, audit final des écritures de stock

| | |
|---|---|
| **Date** | 17-12-2026 |
| **Branche** | `feature/etats-stock-cmup` |
| **Commit** | `46d38ea064ac52e44be16f196be2ceb1e2ddaa05`, identique à `origin/feature/etats-stock-cmup` |
| **Nature** | Audit exhaustif des écritures du registre de stock (mouvements, stock initial) et de la projection (stock disponible) ; test structurel automatisé. **Aucun contournement trouvé, donc aucune modification du code applicatif.** |

---

## A. État initial

| Contrôle | Résultat |
|---|---|
| Branche, HEAD local et distant | `feature/etats-stock-cmup`, `46d38ea` des deux côtés |
| Modifications non commitées H2c-5 et H2c-6 | Présentes : 7 fichiers suivis modifiés et 6 non suivis. Empreintes MD5 et `git diff` relevés **avant** toute intervention. |
| Intégrité de H2c-5 | Conforme à l'empreinte relevée avant H2c-6 |
| Intégrité **à la fin** de H2c-7 | Les 13 fichiers H2c-5 et H2c-6 ont des empreintes identiques, et le `git diff` suivi est identique, octet pour octet |

**Périmètre analysé :**
- `app/` (237 fichiers PHP, en comptant `routes/`, `database/seeders/`, `database/factories/`, `bootstrap/` et `config/`) ;
- `resources/views/` ;
- `database/migrations/` (migrations de données) ;
- les commandes Artisan.

`app/Jobs`, `app/Events`, `app/Listeners` et `app/Observers` n'existent pas. Aucune tâche n'est planifiée (`Kernel::schedule` vide), et aucun import n'écrit le stock : `UsersImport` ne concerne que les comptes.

**Méthode :**
1. Recherches textuelles ciblées : champs de stock, `increment`, `decrement`, `update`, `save`, `forceFill`, `fill`, `create`, `insert`, `upsert`, `updateOrCreate`, `delete`, `DB::table`, `DB::statement`, `DB::unprepared`, SQL brut, assignation en masse depuis la requête.
2. Analyse **instruction par instruction** (découpage au point-virgule, commentaires retirés), qui détecte aussi les écritures écrites sur plusieurs lignes.
3. Suivi des appels indirects : événements de modèle (`creating`, `saving`, `updating`), déclencheurs en base, services appelés, commandes Artisan.
4. Test structurel automatisé (§ D.4), éprouvé par une contre-épreuve sur le code d'avant H2c.

## B. Inventaire exhaustif et classification

**Légende :**
- **A** : écriture légitime dans `RegistreStock` ;
- **B** : lecture seulement ;
- **C** : écriture indirecte déclenchée par `RegistreStock` ;
- **D** : écriture hors registre justifiée (aucune quantité de stock, ou maintenance) ;
- **E** : contournement à corriger ;
- **F** : code mort ou non exécuté.

### B.1 Écritures du stock : toutes de catégorie A

| # | Fichier : méthode | Opération | Impact sur le stock |
|---|---|---|---|
| A1 | `app/Stock/RegistreStock.php` : `entrer` (l. 191) | `Article::whereKey()->increment('stock_disponible', q)` | Projection +q (réception) |
| A2 | `RegistreStock::decrementer` (l. 348), via `sortir` et `rebuter` | `->where('stock_disponible', '>=', q)->decrement(...)` | Projection −q (livraison, rebut), jamais négative |
| A3 | `RegistreStock::comparerEtEcrire` (l. 357), via `ajusterParInventaire` et `realignerProjectionParInventaire` | Comparaison-écriture `where('stock_disponible', attendu)->update([... => cible])` | Projection ± écart d'inventaire ou réalignement |
| A4 | `RegistreStock::definirStockInitial` (l. 286-289) | Comparaison-écriture du stock initial **et** du stock disponible | Ouverture (paramétrage H2b) |
| A5 | `RegistreStock::regulariserStockInitialNegatif` (l. 309-311) | Comparaison-écriture du stock initial seul | Ouverture (régularisation, P-D5) |
| A6 | `RegistreStock::creerArticle` (l. 335) | `Article::create(['stock_initial' => 0, 'stock_disponible' => 0] + …)` | Ouverture à 0 / 0 |
| A7 | `RegistreStock::ecrireMouvement` (l. 368) | `MouvementStock::create([...])` | **Seule** création de mouvement de toute l'application |

**Appelants du registre**, avec leurs autorisations inchangées :

| Appelant | Méthodes | Autorisation |
|---|---|---|
| `ArticleController::store` | `creerArticle` | `can:gerer-stock` |
| `ArticleController::parametrerStock` | `definirStockInitial` | `can:gerer-stock` |
| `ArticleController::miseRebut` | `rebuter` | `can:gerer-stock` |
| `CommandeController::livrer` (réception) | `entrer` | `can:receptionner-commandes` (Gestionnaire seul) |
| `DemandeController::livrer` | `sortir` | `authorize('livrer')`, soit `traiter-demandes` |
| `GestionInventaires::valider` | `ajusterParInventaire`, `realignerProjectionParInventaire` | `authorize('decider')` (ValidateurInventaire, rôle ET permission, non-participation) |
| `RegularisationStockInitial::regulariser` (écran et commande `gestok:stock:stocks-initiaux-negatifs`) | `regulariserStockInitialNegatif` | `can:corriger-cout-stock-initial` sur la route **et** contrôle `$par->can(...)` dans le service (y compris pour la commande) |

### B.2 Écritures indirectes déclenchées par le registre : catégorie C

| # | Fichier : méthode | Déclencheur | Écriture | Justification |
|---|---|---|---|---|
| C1 | `CoutStockInitial::figerAuPremierMouvement` | `MouvementStock::creating`, donc A7 | `UPDATE articles SET cout_stock_initial, cout_stock_initial_fige_le WHERE … fige_le IS NULL AND stock_initial > 0` | **Valorisation**, aucune quantité. Gel unique, sûr sous concurrence (H2c-6, § A.3, test à deux processus). |
| C2 | `MouvementStock::saving` et `updating` | A7 | Aucune écriture : contrôles (sens réservé aux ajustements, origine connue, existante, immuable) | Gardes conservées |
| C3 | `Article::saving` | A6 (`Article::create`) | `parametre_le` à la création, garde du stock initial négatif, coût figé protégé | Comportement du modèle conservé |
| C4 | Déclencheur en base `mouvements_origine_immuable` | Toute mise à jour de mouvement | Refus de la modification de l'origine | Protection en base, aucune écriture |

### B.3 Écritures hors registre justifiées : catégorie D (aucune quantité de stock)

| # | Fichier : méthode | Opération | Justification |
|---|---|---|---|
| D1 | `ArticleController::update` (modification classique) | `$article->update(['code', 'libelle', 'categorie_id', 'type_article_id'])` | Colonnes descriptives ; un `stock_disponible` injecté est **refusé** (H2b) |
| D2 | `ArticleController::parametrerStock` | `$article->update(['prix_unitaire', 'stock_securite'])` | Prix actuel et seuil d'alerte, pas des quantités ; le stock passe par A4 |
| D3 | `ArticleController::destroy` | `$article->update(['archiver' => 1])` | Archivage logique, sans suppression physique |
| D4 | `CoutStockInitial::corriger` (écran `CoutStockInitialController::corriger`, commande `gestok:stock:couts-initiaux`) | `forceFill(['cout_stock_initial', …])->save()` et journal `CorrectionCoutStockInitial` | Valorisation, correction exceptionnelle autorisée (SuperAdmin), motivée, journalisée |
| D5 | `CoutStockInitial::figerAuParametrage` | `UPDATE articles SET cout_stock_initial …` (conditionnel) | Valorisation ; sans effet depuis H2b (voir F5) |
| D6 | `RegularisationStockInitial::regulariser` | `Journal::create` (`regularisations_stock_initial`) | Journal métier ; le stock passe par A5 |
| D7 | Migration `2026_11_29_000006_tracer_l_origine_des_mouvements_de_stock` | `DB::table('mouvement_stocks')->where('id', …)->update([source_type, source_id, reference_source])` | **Maintenance historique**, exécutée une fois avec les migrations : renseigne l'origine des anciens mouvements d'après leur motif. Ne touche ni quantité, ni date, ni prix. Sans effet sur une base vierge (GESTOK n'est pas encore déployé). |
| D8 | Migration `2026_11_30_000001_memoriser_le_parametrage_des_articles` | `UPDATE articles SET parametre_le = …` | Maintenance, hors stock |
| D9 | `App\Support\ProtectionsBase`, `IdentifiantsPublics`, `NumerotationInventaires` et `NumerotationDemandes` | `DB::unprepared` et `DB::statement` (déclencheurs, `ALTER`, compteurs de numérotation) | Définition du schéma ou numérotation, sans écriture de stock |
| D10 | `database/factories/ArticleFactory.php` | Attributs par défaut `stock_initial = 0`, `stock_disponible = 0` | Outillage de test, jamais exécuté par l'application |

### B.4 Lectures : catégorie B

| Composant | Occurrences |
|---|---|
| Calculs du registre et de la valorisation | `Inventaires\LectureStock` (agrégats `mouvement_stocks`), `Etats\Valorisation`, `Etats\EtatsStock`, `Etats\EtatsArticles`, `Etats\EtatsDemandes` |
| Tableaux de bord | `TableauxDeBord\Indicateurs`, `Espaces\Gestionnaire`, `Espaces\Consultant` |
| Exports et listes | `Exports\ArticlesExport`, `Exports\Etats\StockParArticleExport`, `MouvementStockController::index`, `InventaireController` (affichage des projections), `Etats\*Controller` |
| Diagnostics en lecture seule | `DiagnosticCoherenceStock` (`SET TRANSACTION READ ONLY`), `DiagnosticDoubleComptageStock` (aucune écriture, vérifié), parties « état » de `StocksInitiauxNegatifs` et `CoutsStockInitial` |
| Contrôles de saisie | Règles de validation de `ArticleController` et `CoutStockInitialController` ; messages `$erreurs['stock_disponible']` |
| Données de journal | Tableaux `['stock_disponible' => …]` passés à `JournalInventaires::consigner` (`GestionInventaires`) ; libellés de `HistoriqueInventaire` |
| Lectures internes du registre | `RegistreStock::etat`, `variationDepuis`, `controlerDisponibilite` (lectures verrouillantes) ; `OrigineOperation` (aucune écriture) |
| Vues | `resources/views/**` : affichage seulement (aucune requête d'écriture dans les vues) |

### B.5 Code mort ou non exécuté : catégorie F

| # | Élément | Constat |
|---|---|---|
| F1 | `ArticleController.php`, l. 118-144 | Ancienne méthode `update` **commentée** (`/* … */`), qui écrivait `stock_disponible` ; non exécutée |
| F2 | `resources/views/articles/Others/*.blade.php` | Anciennes vues référencées par **aucun** contrôleur. `create.blade.php` contient un champ `stock_disponible` publié vers `articles.store` ; même appelée, cette route refuse toute valeur non nulle (H2b) et crée l'article par le registre. |
| F3 | `resources/views/demandes/gestionnaire.blade copy.php` | Copie de vue non référencée |
| F4 | `RegularisationStockInitial::$enCours` | Drapeau qui n'est plus positionné depuis H2c-6 ; encore lu par `Article::saving` (à traiter en H2d) |
| F5 | `CoutStockInitial::figerAuParametrage` | Toujours appelé, mais sans effet depuis H2b (le stock initial n'est plus modifiable après des mouvements) |
| F6 | `DemandeController.php`, l. 460 (`// $articles = Article::all();`) | Ligne commentée |

### B.6 Catégorie E : aucune

**Aucun contournement n'a été trouvé.**

Les 7 écritures de stock (A1 à A7) sont toutes dans `RegistreStock`. Aucune autre instruction de l'application ne crée, ne modifie ni ne supprime un mouvement. Aucune ne modifie `stock_disponible` ou `stock_initial` en dehors du registre, que ce soit :
- directement ;
- par une affectation de propriété ;
- par un tableau d'attributs ;
- par SQL brut ;
- par une assignation en masse depuis la requête.

**Suppression ou modification de mouvements :**
- aucune instruction de l'application ne modifie ni ne supprime un mouvement ;
- la cascade `mouvement_stocks.article_id ON DELETE CASCADE` n'est jamais déclenchée par l'application : articles, catégories et types sont **archivés**, jamais supprimés physiquement ;
- l'origine d'un mouvement est protégée par le modèle et par le déclencheur en base.

## C. Corrections

**Aucune correction applicative n'était nécessaire**, puisqu'il n'y a pas de catégorie E. Aucun fichier de l'application n'a été modifié en H2c-7.

| Fichier | Nature |
|---|---|
| `tests/Feature/Stock/H2c7EcrituresHorsRegistreTest.php` | **Créé** : test structurel (§ D.4) |
| `docs/RAPPORT_H2C_7_AUDIT_FINAL_ECRITURES_STOCK.md` | **Créé** : présent rapport |

## D. Tests

### D.1 MariaDB 10.11.14 (exécuté)

| Commande | Résultat |
|---|---|
| `php artisan test tests/Feature/Stock/H2c7EcrituresHorsRegistreTest.php` | **3 / 3** (29 assertions) |
| `php artisan test` (suite complète) | **1 175 réussis, 0 ignoré, 2 échecs** (9 544 assertions). Les 2 échecs sont historiques (Breeze : `AuthenticationTest::test_users_can_logout`, `ExampleTest`). Total = 1 172 (H2c-6) + 3. |

### D.2 MySQL 8.0.33 (exécuté, instance jetable locale, arrêtée ensuite)

**Suite complète** (`phpunit -c phpunit-mysql8.xml tests`, base `gestok_h2a_test`) : **1 177 tests, 1 170 réussis, 7 échecs, 1 avertissement PHPUnit.**

| Échec ou avertissement | Origine |
|---|---|
| `AuthenticationTest::test_users_can_logout`, `ExampleTest` | **Historiques** (Breeze), identiques à MariaDB |
| `CorrectifsFinauxTransactionsTest` (3 tests), `Lot3NumerotationConcurrenceTest` (1), `Lot0\SchemaBaseDeTestTest::test_les_tests_ciblent_la_base_isolee` (1) | **Environnement** : garde-fous exigeant que la base s'appelle exactement `gestok_test`, alors que l'instance utilisait `gestok_h2a_test` |
| Avertissement « `Tests\Support\GardeBaseDeTest` does not extend TestCase » | Invocation : le dossier `tests/` passé en argument inclut `tests/Support` (classe utilitaire, pas un test) |

**Rejeu des 3 fichiers** avec une base nommée `gestok_test` sur la même instance MySQL 8 (configuration locale hors dépôt) : `CorrectifsFinauxTransactionsTest` 3 / 3, `Lot3NumerotationConcurrenceTest` 1 / 1, `SchemaBaseDeTestTest` 4 / 4.

**Conclusion MySQL 8 : toute la suite réussit, sauf les 2 échecs historiques.**

### D.3 Couverture fonctionnelle, transactionnelle, de concurrence et de sécurité (incluse dans les deux campagnes)

| Thème | Tests |
|---|---|
| Création, stock initial, régularisation | `H2c6StockInitialTest`, `H2c6StockInitialTransactionsTest`, `ParametrageStockH2bTest`, `CoutStockInitialTest`, `CorrectionsAuditGlobalTest`, `LotE/*` |
| Mise au rebut | `H2c2MiseAuRebutTest`, `H2c2MiseAuRebutTransactionsTest`, tests H2c-0 |
| Réception | `H2c3ReceptionTest`, `H2c3ReceptionTransactionsTest`, `CommandesTest`, `DoubleComptageStockTest`, `ReceptionCommandeConcurrenceTest` |
| Livraison | `H2c4LivraisonTest`, `H2c4LivraisonTransactionsTest`, `L14/*` (dont `LivraisonConcurrenceTest`) |
| Inventaire | `H2c5ValidationInventaireTest`, `H2c5ValidationInventaireTransactionsTest`, `tests/Feature/Inventaire` |
| Registre | `RegistreStockTest`, `RegistreStockTransactionsTest` (transaction exigée, verrous, verrou périmé, relecture sous verrou) |
| Mouvements, CMUP, états | `tests/Feature/Etats`, `InventaireEtatsAjustementsTest`, tests de valorisation des fichiers H2c |
| Atomicité, absence de doublon, reprises | Tests d'interblocage transitoire et persistant de H2c-2 à H2c-6 ; pannes simulées ; jeton anti-rejeu ; unicité de la ligne d'inventaire |
| Stock jamais négatif | Décrément conditionnel (rebut, livraison) ; refus d'un inventaire qui rendrait le stock négatif |
| Cohérence registre / projection | Invariant différentiel (H2c-0, H2c-2 à H2c-6) ; écarts historiques conservés |
| Concurrence réelle (seconde connexion) | H2c-0, H2c-1 et H2c-2 à H2c-6, `L14`, `Finalisation` |
| Droits | `MatriceAccesModulesTest`, `ConsultantSocleTest`, `A1CommandesTest`, `CircuitDemandesTest`, `InventaireSecuriteTest`, tests de droits H2c-2 à H2c-6 |

**Contournement des droits par un autre chemin :** le registre n'a que les 7 appelants ci-dessus, chacun derrière son contrôle d'accès inchangé. La liste est **figée** par `test_appelants_du_registre_figes` : tout nouvel appelant fait échouer le test et impose une revue.

### D.4 Test structurel `H2c7EcrituresHorsRegistreTest`

| Test | Objet |
|---|---|
| `test_le_detecteur_reconnait_les_contournements_et_ignore_les_fausses_alertes` | **Cas témoins.** 14 contournements détectés : création ou instanciation de mouvement, écriture SQL ou par requête sur `mouvement_stocks`, écriture du stock sur plusieurs lignes, `increment`, `forceFill`, `DB::table('articles')`, SQL brut, assignation en masse depuis la requête, affectation de propriété, élément de tableau d'attributs (`$valeurs['stock_initial'] = …`). 11 fausses alertes ignorées : données de journal, lectures, écritures sans champ de stock (prix, seuil, archivage), validation, commentaire, gel du coût (`stock_initial` en simple condition), message d'erreur `$erreurs['stock_disponible']`, comparaison. |
| `test_aucune_ecriture_de_stock_hors_registre_dans_le_code_applicatif` | Analyse de tout le code applicatif : **aucune écriture hors `RegistreStock`**. Contre-épreuve intégrée : au moins 7 écritures sont reconnues **dans** le registre. |
| `test_appelants_du_registre_figes` | Les fichiers appelant le registre et leurs méthodes d'écriture correspondent exactement à la liste attendue (B.1) |

**Contre-épreuve sur le code d'avant H2c**, exécutée hors du dépôt : le détecteur, appliqué aux fichiers du commit `97d33fa`, retrouve les **12 écritures directes** de l'époque dans les 5 fichiers concernés :
- mouvements créés directement ;
- `increment` et `decrement` ;
- comparaison-écriture de l'inventaire ;
- `forceFill` de la régularisation ;
- écriture indirecte par tableau `$valeurs['stock_initial']`, puis `update($valeurs)`.

Cette contre-épreuve a conduit à deux ajustements du détecteur avant sa version finale :
1. l'ajout de la règle « élément de tableau d'attributs », qui comble un faux négatif ;
2. l'exclusion des tableaux de messages (`$erreurs`), qui supprime une fausse alerte.

Une première version signalait aussi, à tort, le gel du coût (C1), où `stock_initial` n'apparaît qu'en condition. La règle a été restreinte aux **clés d'écriture** (`'stock_…' =>`).

## E. Régressions

| Domaine | Vérification |
|---|---|
| CMUP et valorisation | `tests/Feature/Etats` (68 tests) et tests de valorisation des phases H2c réussis sur les deux moteurs |
| Stock initial | Règles H2b et P-D5, gel du coût unique (H2c-6) |
| Inventaires | Dossier `Inventaire` (85 tests) réussi ; faux refus de H2c-0 corrigé (H2c-5) |
| Réception, livraison, mise au rebut | Tests H2c-2 à H2c-4, `L14`, `Finalisation` |
| Droits | Matrices d'accès et tests de sécurité réussis |
| Quantités accordées après rejet | `Lot2HistoriqueRejetsTest`, `CorrectifsFinauxTest`, `QuantitesAccordeesSansAccordTest` réussis |
| Phases H2c-2 à H2c-6 | Tous leurs tests réussis ; modifications H2c-5 et H2c-6 intactes (A) |

**Aucune régression.** Les seuls échecs sont les 2 échecs historiques Breeze, sur les deux moteurs.

## F. Réserves

1. **Protection au niveau du code et des tests, pas au niveau des modèles.** `Article::$fillable` contient toujours `stock_disponible` et `stock_initial`, et les mouvements restent modifiables par Eloquent ou SQL direct. Aucun code applicatif ne le fait aujourd'hui (démontré, et surveillé par le test structurel), mais une écriture future reste techniquement possible. → **H2d** (gardes des modèles), puis H2e (protections en base, sur décision).
2. **Limites du test structurel :** analyse lexicale, et non sémantique. Une écriture très indirecte, par exemple par un nom de colonne construit dynamiquement ou par réflexion, échapperait à la détection. Le test figé des appelants et l'audit ci-dessus compensent cette limite, sans la supprimer.
3. **Maintenance historique (D7) :** la migration de renseignement des origines écrit dans `mouvement_stocks` hors du registre. Elle est justifiée (exécution unique, métadonnées seulement, sans effet sur une base vierge) et n'a pas été modifiée.
4. **Code mort (F1 à F6) :** documenté, non supprimé (hors périmètre). Le drapeau `enCours` (F4) relève de H2d.
5. **Données de test :** les outils de test (`OutilsInventaire`, fabriques) écrivent directement en base pour préparer les situations ; c'est hors code applicatif. Ils devront être adaptés lorsque H2d posera les gardes.
6. **Tentatives de la régularisation (1 → 3, H2c-6)** : à confirmer lors de la revue de H2c-6.

## G. Conclusion

**Toutes les écritures applicatives du registre de stock (mouvements, stock initial) et de la projection (stock disponible) passent par `RegistreStock`.**

- 7 écritures légitimes, toutes dans le registre (A) ;
- 4 effets indirects maîtrisés (C) ;
- 10 écritures hors registre justifiées, aucune ne touchant une quantité de stock (D) ;
- 6 éléments de code mort documentés (F) ;
- **aucun contournement (E)**.

Le résultat est démontré par l'audit et par un test structurel éprouvé par des cas témoins et par une contre-épreuve sur le code d'avant H2c. Il est validé par la suite complète sur MariaDB et sur MySQL 8, avec seulement les 2 échecs historiques Breeze.

**H2c-7 est terminé et prêt pour revue. H2c est clos sur le plan applicatif.** Les réserves 1 et 4 relèvent de H2d, qui n'est pas commencé.

**État Git :**
- HEAD `46d38ea` (identique à la branche distante) ; aucun commit, aucun push, aucune migration ; `main` et `develop` non touchées.
- Fichiers suivis modifiés (H2c-5 et H2c-6, intacts) : `ArticleController.php`, `AnalyseInventaire.php`, `GestionInventaires.php`, `RegistreStock.php`, `RegularisationStockInitial.php`, `H2c0ConcurrenceTest.php`, `H2c0ReferenceEcrituresTest.php`.
- Fichiers non suivis : H2c-5 (3), H2c-6 (3), H2c-7 : `tests/Feature/Stock/H2c7EcrituresHorsRegistreTest.php` et `docs/RAPPORT_H2C_7_AUDIT_FINAL_ECRITURES_STOCK.md`.
- `git diff --check` : aucun défaut.

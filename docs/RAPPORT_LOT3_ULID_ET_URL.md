# GESTOK : évolution du module Demandes, lot 3 (identifiants publics, numéro métier, URL)

**Date :** 29/11/2026

**Branche :** `feature/evolution-module-demandes`

**Statut :** implémenté et testé en local (`gestok_test`, MariaDB et MySQL 8). Aucun commit.

**Ordre suivi (D13) :** remplacements temporaires, puis demandes, commandes, utilisateurs. Chaque module a été suivi de la suite complète avant de passer au suivant.

---

## 1. Principes (D11, D15)

- **Les clés primaires numériques restent les clés internes.** Relations, clés étrangères, requêtes, authentification et rôles Spatie sont inchangés.
- **Chaque ressource concernée reçoit une colonne `ulid`** : `CHAR(26)`, unique, obligatoire, en minuscules. Elle est remplie à la création et sert de **clé de route** : `route('…', $modele)` produit l'URL avec l'ULID.
- **L'ULID n'autorise rien.** Les politiques, les middlewares `can:` et les contrôles métier existants restent la seule protection. Ils ont été conservés à l'identique et testés par accès direct.
- **L'ULID n'est pas le numéro métier.** Les demandes reçoivent en plus un numéro `DEM-AAAA-NNNNNN` (D12).

## 2. Composants communs

| Composant | Rôle |
|---|---|
| `App\Models\Concerns\AIdentifiantPublic` | Trait des modèles : `HasUlids` de Laravel, avec `uniqueIds() = ['ulid']`. La clé primaire reste donc auto-incrémentée. `getRouteKeyName() = 'ulid'` |
| `App\Support\IdentifiantsPublics` | Utilisé par les migrations : ajout non destructif de la colonne, remplissage des lignes existantes, passage à NOT NULL, unicité. Retour arrière propre |
| `App\Http\Controllers\Concerns\ResoutIdentifiantsPublics` | Utilisé par les contrôleurs : `trouverParIdentifiantPublic` (et sa variante verrouillée), `versUrlCanonique` (redirection 302) |
| `App\Demandes\NumerotationDemandes` | Numéro métier des demandes, généré de façon centralisée, atomique et sûre en concurrence |

## 3. Compatibilité avec les anciennes URL (D14)

| Requête reçue | Comportement |
|---|---|
| ULID valide (minuscules) | URL canonique : traitement normal, **jamais de redirection** (pas de boucle) |
| ULID en majuscules | Une seule redirection 302 vers la forme en minuscules |
| **Ancien identifiant numérique, en consultation (GET)** | Ressource retrouvée, **puis contrôles d'autorisation habituels du contrôleur**, puis **302** vers l'URL ULID. Les paramètres de requête sont conservés |
| Ancien identifiant numérique, sans autorisation | **403** (ou la redirection existante vers la connexion pour un invité). Aucune redirection, aucun ULID dans la réponse |
| Ressource inexistante, ou valeur ni ULID ni nombre | **404** |
| **Ancien identifiant numérique sur une action** (POST, PUT, PATCH, DELETE) | **404, sans aucun effet.** Une redirection 302 transformerait l'action en consultation (GET) ; un ancien formulaire en cache ne peut donc plus agir. **Confirmé par la décision D1 des correctifs finaux** |

Pages concernées par la redirection : fiche et modification d'une demande (`demandes/{x}`, `demandes/{x}/edit`), d'une commande, d'un utilisateur. Le module des intérims n'a aucune page de consultation par identifiant : sa seule route avec identifiant est l'action de révocation.

## 4. Module par module

### 4.1 Remplacements temporaires (intérims)

- **Migration :** `2026_11_29_000002_identifiant_public_interims_validation.php`.
- **Route :** `PATCH interims-validation/{x}/revoquer` (middleware `can:gerer-utilisateurs` inchangé).
- **Code :** `InterimValidation` (trait), `InterimValidationController::revoquer`, `users/interims.blade.php`.
- **Hors URL :** les listes de remplaçants envoient l'identifiant interne de l'utilisateur dans le **corps** du formulaire (`user_id`), et non dans l'URL. Ce comportement est conservé.

### 4.2 Demandes

- **Migration :** `2026_11_29_000003_identifiants_publics_et_numero_des_demandes.php`.
  - ULID pour `demandes` et `article_demande` ;
  - colonne `demandes.numero`, unique et obligatoire ;
  - table `compteurs_numeros` (clé primaire `prefixe`, `annee`) ;
  - les demandes existantes reçoivent leur numéro selon l'année puis l'ordre de leur création.
- **Routes (16) :**
  - ressource `demandes/{x}` : consultation, modification, mise à jour, archivage ;
  - 10 actions `demandes/{x}/…` ;
  - lignes : `article-demandes/{x}` (PUT) et `article-demande/{x}` (DELETE).
- **Contrôleurs :**
  - toutes les résolutions `findOrFail($id)` et `whereKey($id)` de `DemandeController` et `ArticleDemandeController` sont remplacées, verrous conservés ;
  - redirection 302 dans `show` et `edit` ;
  - formulaire d'ajout de ligne : le champ caché `demande_id` (corps de requête) envoie l'ULID ; l'identifiant interne reste accepté.
- **Vues :**
  - 9 vues de demandes : 86 lignes (liens, formulaires, identifiants des fenêtres dans le HTML, désormais par ULID) ;
  - quantités accordées : les clés `quantite_accordee[article_id]` restent les identifiants internes des **articles**, dans le corps du formulaire (module des articles hors périmètre).
- **Numéro métier (D12, D16) :**
  - **génération :** une seule instruction `INSERT … ON DUPLICATE KEY UPDATE dernier = LAST_INSERT_ID(dernier + 1)` par création. Le verrou de ligne porte sur le compteur de l'année ; `LAST_INSERT_ID()` est propre à la connexion. Résultat : ni doublon ni interblocage ;
  - **unicité :** garantie par la contrainte en base ;
  - **immuabilité :** le numéro n'est pas assignable en masse, et toute modification forcée lève une exception ;
  - **attribution :** dans l'événement `creating` du modèle, c'est-à-dire pour toute création, y compris par les fabriques ;
  - **affichage :** en-tête de la fiche (« Détail demande DEM-2026-000005 »), exports `DemandesExport` et `ArticleDemandesExport` (colonne « Numéro » en tête).

### 4.3 Commandes

- **Migration :** `2026_11_29_000004_identifiants_publics_des_commandes.php` (`commandes`, `article_commande`).
- **Routes (9) :**
  - ressource `commandes/{x}` ;
  - `commandes/{x}/valider`, `/livrer`, `/soumettre` ;
  - lignes `article-commandes/{x}` et `article-commande/{x}`.
- **Contrôleurs :**
  - `CommandeController` : `show` et `edit` avec redirection 302, après le contrôle A1 du Consultant (commande non réceptionnée : 403) ;
  - `ArticleCommandeController` : `commande_id` du formulaire accepté en ULID, converti en clé interne **avant** les validations existantes, qui sont inchangées.
- **Redirection corrigée :** après la modification d'une commande, `route('commandes.index', $id)` ajoutait l'identifiant numérique à l'URL de la liste. Le retour se fait désormais vers `route('commandes.index')`.
- **Vues :** `index` (8 lignes), `show` (23 lignes, avec le JavaScript des fenêtres de modification des lignes), `edit`.
- **Hors URL :** les clés `quantites[id de ligne]` de la fenêtre de réception restent les identifiants internes, dans le corps du formulaire, et le traitement de la réception est inchangé.
- **Référence métier :** le numéro de bon de commande existant reste inchangé.

### 4.4 Utilisateurs

- **Migration :** `2026_11_29_000005_identifiant_public_des_utilisateurs.php`.
- **Routes (7) :** ressource `users/{x}` et `users/{x}/bloquer`, `/debloquer`, `/reactiver`.
- **Contrôleur :** `UserController`, avec redirection 302 dans `show` et `edit` **après** `authorize('view')` ou `authorize('update')`.
- **Vues :** `index`, `show`, `edit`.
- **Hors URL :** l'authentification, les sessions, les rôles, les historiques et le lien de vérification d'adresse électronique de Laravel (`verify-email/{id}/{hash}`, signé) utilisent toujours la clé interne. Ce dernier relève de l'authentification, hors du périmètre de la mission.

## 5. Inventaire des usages examinés (D13)

| Catégorie | Constat |
|---|---|
| Routes | 33 routes avec identifiant dans les quatre modules : toutes résolues par ULID |
| Contrôleurs | Plus aucun `findOrFail($id)` ni `whereKey($id)` sur ces ressources |
| Middlewares et politiques | Inchangés ; ils opèrent sur le modèle résolu |
| Liens des vues | Plus aucun `route(…, $x->id)` pour ces ressources (recherche vide) |
| Formulaires | Champs cachés `demande_id` et `commande_id` envoyés en ULID ; clés internes conservées dans le corps des requêtes pour les articles, les lignes de réception et les listes d'utilisateurs |
| JavaScript et AJAX | Identifiants des fenêtres et sélecteurs jQuery passés en ULID. Les appels AJAX de l'organisation (départements, services) sont hors périmètre ; une anomalie historique y est relevée (§ 8) |
| Exports | Numéro métier ajouté aux exports des demandes ; aucun export n'exposait d'identifiant interne |
| PDF des états | Aucun identifiant interne affiché ; inchangés |
| Notifications | Aucune pour ces modules |
| Motifs des mouvements de stock | **Inchangés** (§ 6) |

## 6. Motifs de mouvements et prévention des doubles livraisons (D16)

Le motif `Livraison demande N° {id}` est **conservé tel quel**. C'est la clé du contrôle anti-rejeu de la livraison, vérifiée par plusieurs tests de concurrence et de relance.

Le remplacer par le numéro métier exigerait de modifier ce contrôle ainsi que les mouvements déjà enregistrés. **Proposition à valider :**
1. ajouter une colonne `mouvement_stocks.demande_id` (liaison interne et nouveau contrôle anti-rejeu, qui accepterait aussi l'ancien format) ;
2. puis écrire le motif avec le numéro métier.

## 7. Vérification des migrations sur des données existantes

Script local sur `gestok_test` (jeu de recette : 15 comptes, 9 demandes, 9 lignes, 1 commande, 1 intérim) :
1. retour arrière des 4 migrations du lot 3 : colonnes et tables supprimées proprement ;
2. ré-application.

| Table | Lignes | ULID distincts | ULID nuls |
|---|---|---|---|
| `interims_validation` | 1 | 1 | 0 |
| `demandes` | 9 | 9 | 0 |
| `article_demande` | 9 | 9 | 0 |
| `commandes` | 1 | 1 | 0 |
| `article_commande` | 0 | 0 | 0 |
| `users` | 15 | 15 | 0 |

- Numéros attribués : `DEM-2026-000001` à `DEM-2026-000009`, compteur de l'année à 9.
- **Toutes les autres colonnes** (clés primaires, clés étrangères, données) et les mouvements de stock sont **identiques** avant et après (empreinte comparée).

## 8. Anomalie historique relevée (non corrigée)

**`GET /departements/{id}/services`** pointe vers `DepartementController::services`, une méthode **inexistante** dès le commit de départ `97c9a56`. La route renvoie donc une erreur 500. Elle est appelée par `partials/public/scripts.blade.php` (l. 98-102), dans les formulaires d'organisation.

Il s'agit d'un autre module, hors du périmètre de la mission : rien n'a été corrigé, la décision est à prendre.

## 9. Tests

**Fichiers :**
- `tests/Feature/Evolution/Lot3IdentifiantsPublicsTest.php` (13 tests, 146 vérifications) ;
- `tests/Feature/Evolution/Lot3NumerotationConcurrenceTest.php` (1 test, 12 vérifications).

| N° | Couverture |
|---|---|
| 31 et 32 | ULID unique, en minuscules et stable pour les intérims, demandes, lignes, commandes, lignes de commande et utilisateurs ; clé primaire toujours entière et auto-incrémentée |
| 33 | Format `DEM-AAAA-NNNNNN`, séquence annuelle, année de création (compteur 2027 distinct), immuabilité, unicité en base |
| 34 | **Concurrence réelle :** 6 processus PHP, chacun avec sa connexion MySQL, qui créent ensemble 48 demandes en départ synchronisé. Résultat : 48 numéros distincts et consécutifs, aucune erreur |
| 35 à 38 | Nouvelles URL de chaque module, présentes dans les pages ; absence d'URL numérique |
| 39 | Redirection 302 des anciennes URL (fiche et modification), paramètres de requête conservés |
| 40 | Ancienne URL non autorisée : 403, sans en-tête `Location` ni ULID dans la réponse (demandeur d'une autre entité, Consultant sur une commande non réceptionnée, compte sans droit de gestion) |
| 41 | Accès directs par ULID hors périmètre : 403 ; ULID inconnu ou mal formé : 404 |
| 42 | Formulaires (ajout de lignes par ULID) ; routes AJAX d'organisation toujours protégées |
| 43 | Exports avec le numéro métier |
| 44 | Pas de boucle : l'URL canonique répond 200, l'ULID en majuscules redirige une seule fois |
| 45 | Clés étrangères internes cohérentes ; ULID obligatoire en base ; migrations vérifiées sur données (§ 7) |

**Tests existants adaptés :**
- les tests qui construisaient les URL avec `$x->id` passent désormais le modèle ou son ULID (23 fichiers de tests existants modifiés au total sur la mission, voir le rapport global) ;
- 2 tests de concurrence écrivent des lignes par SQL brut et fournissent maintenant l'ULID (une insertion sans ULID est refusée par la contrainte NOT NULL, ce qui est voulu) ;
- la matrice d'accès utilise des URL avec ULID, pour continuer à tester les vraies actions ;
- l'en-tête de l'export des demandes contient la colonne « Numéro ».

## 10. Risques et points à valider

1. **Actions par identifiant numérique en 404** (§ 3) : à confirmer.
2. **Marque-pages et liens externes :** les consultations sont redirigées. Durée de la période de transition à décider, avant le passage éventuel à une réponse 404.
3. **Insertions SQL directes** (scripts, imports hors Eloquent) dans les six tables : elles doivent désormais fournir `ulid`, et `numero` pour les demandes.
4. **Motif des mouvements de stock :** voir § 6.
5. **États PDF des demandes :** ils n'affichent pas le numéro métier. L'y ajouter changerait la mise en page des documents, et n'a pas été fait.

## 11. Mise à jour : correctifs finaux (29/11/2026)

Voir `docs/RAPPORT_CORRECTIFS_FINAUX.md`.

- **D1 confirme le comportement du § 3 :**
  - consultation par identifiant numérique : 302 après autorisation ;
  - action par identifiant numérique : 404 ;
  - redirections maintenues **sans date d'expiration**, sans mécanisme d'expiration automatique.

  Aucune modification de code ; scénarios 1 à 9 testés.
- **D2 remplace la proposition du § 6 :**
  - origine générique des mouvements (`source_type`, `source_id`, `reference_source`) ;
  - motif de livraison `Livraison demande DEM-AAAA-NNNNNN` ;
  - anti-double livraison par l'origine, qui reconnaît toujours l'ancien motif ;
  - migration `2026_11_29_000006` non destructive.
- **D5 traite le point 5 du § 10 :** le numéro métier figure dans les quatre états PDF des demandes.

## 12. Mise à jour : anomalie B (30/11/2026)

- **Route corrigée :** `GET /departements/{id}/services` (§ 8) appelle désormais `DepartementController::services`, qui renvoie `id` et `nom` triés, ou 404.
- **JavaScript commun :** il lit `service.nom`.


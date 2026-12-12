# GESTOK : lot E (harmonisation des interfaces, circuit des commandes, codification des articles)

**Branche :** `feature/etats-stock-cmup`, à partir du commit `67cee43` (lots A à D). Le travail n'est **pas commité**.
**Base utilisée :** `gestok_test` (locale) uniquement. Aucune migration créée ni exécutée, aucune intervention sur une base réelle.

## 1. Synthèse

| Lot | Demande | Résultat |
|---|---|---|
| E1.1 | Boutons après le tableau des articles | Fait pour le détail d'une demande, et de la même façon pour le détail d'une commande. Ordre : informations, circuit, tableau des articles, actions, puis historique. |
| E1.2 | Boutons homogènes | Fait. Une zone d'actions commune (`partials/zone-actions`) : même hauteur (2,5 rem), largeur minimale commune, alignement et espacement réguliers, pleine largeur sur mobile. Couleurs et icônes inchangées. |
| E1.3 | Toute action de la liste aussi dans le détail | Fait, avec deux services centraux qui reprennent les règles des routes : `App\Interface\ActionsDemande` et `App\Interface\ActionsCommande`. Demandes : Modifier, Soumettre, Valider, Rejeter, Accepter les quantités, **Livrer**, Confirmer la réception, Supprimer. Commandes : Modifier, Soumettre, Valider, Rejeter, **Réceptionner**, Supprimer. Aucun doublon (l'ancien « Soumettre » placé sous le tableau a été déplacé dans la zone). |
| E2 | Message après la création d'une commande | Fait. Même mécanisme que pour les demandes (A1) : message bleu juste sous « Commande créée », affiché une seule fois, uniquement après une création réussie. |
| E3 | Rejet aussi dans la liste des commandes | Fait. Icône de rejet dans la liste et une seule fenêtre de motif pour toute la page. La liste et le détail appellent la **même route** `commandes.rejeter`, donc le même `CommandeController::rejeter` : motif obligatoire contrôlé côté serveur, journal, auteur et date, décision 3.6. |
| E4 | Onglets À traiter, Validées, Rejetées | Fait, côté serveur, d'après la dernière décision du Validateur commande (journal `historique_commandes`). Une commande ne figure que dans un seul onglet. Une commande rejetée puis resoumise revient dans « À traiter », et le rejet reste dans l'historique. |
| E5 | Codification des articles | Fait. Code = code du type + `_` + suffixe. Règle unique côté serveur (`App\Articles\CodificationArticle`), appliquée à la création et à la modification. Le préfixe est affiché et actualisé au changement de type. Les anciens codes sont conservés. |
| E5 (complément) | Cohérence des codes de types d'articles | Fait. Même règle pour les codes de types (majuscules, chiffres, tirets intérieurs, ni espace ni underscore, 50 caractères au plus), contrôlée côté serveur et unique. Les anciens codes ne sont jamais transformés : ils se régularisent explicitement, et la régularisation est journalisée. Un type au code non conforme ne codifie aucun article. Le code d'un type est verrouillé dès que des articles portent son préfixe. Voir le § 2.4. |

## 2. Fonctionnement détaillé

### 2.1 Actions (E1, E3)

- `ActionsDemande::pour($user, $demande)` et `ActionsCommande::pour($user, $commande)` renvoient, pour chaque action, si elle est autorisée. Les conditions sont celles des routes : politiques `DemandePolicy`, capacités, statut, indicateurs du circuit, décision 3.6 (pas de décision sur sa propre soumission) et interdiction de décider sur sa propre demande.
- **Ces services ne servent qu'à l'affichage.** Les routes conservent tous leurs contrôles serveur ; les tests vérifient les accès directs refusés.
- La liste des commandes utilise `ActionsCommande` pour Valider, Rejeter et Réceptionner, exactement comme le détail.
- Les fenêtres de réception et de rejet des commandes sont des vues partielles communes à la liste et au détail (`commandes/partials/reception` et `rejet_modal`).

### 2.2 Onglets des commandes (E4)

Classement (`Commande::ongletSuivi()`) :

| Onglet | Règle |
|---|---|
| **Validées** | `validation = 1`. Cet indicateur n'est posé **que** par l'action de validation (`CommandeController::valider`, vérifié dans le code), journalisée depuis le lot C. Les commandes validées avant le journal sont donc classées correctement. |
| **À traiter** | Soumise (« Prête pour validation »), sans décision. Une commande corrigée puis resoumise y revient. |
| **Rejetées** | Dernier événement du journal = rejet (commande revenue « En préparation », pas encore resoumise). |
| **En préparation** | Brouillons jamais soumis, onglet visible des seuls préparateurs (Gestionnaire, SuperAdmin), pour ne perdre aucune commande de la liste existante. |

- Les compteurs des onglets correspondent aux listes réellement affichées.
- Recherche, pagination et tri : un tableau DataTables par onglet, comme pour les demandes.
- **Consultant :** liste unique des commandes réceptionnées, inchangée.

### 2.3 Codification (E5)

- **Suffixe :** lettres majuscules, chiffres et tirets intérieurs (convention déjà présente, par exemple `ART-00001`). L'underscore est réservé au séparateur.
- **Normalisation de la saisie :** espaces de début et de fin retirés, lettres passées en majuscules. Aucun code déjà enregistré n'est transformé.
- **Contrôles côté serveur :**
  - type existant et non archivé (le type actuel d'un article reste accepté) ;
  - préfixe exact du type ;
  - suffixe obligatoire et au bon format ;
  - longueur maximale de 255 caractères ;
  - unicité selon la même règle qu'avant (`unique:articles`, articles archivés compris).
- **Requête directe :** un code complet (`code`) n'est accepté que s'il commence par le préfixe du type. `001`, `ARTICLE_001`, `MATINF_001` (pour ARTIMP), `ARTIMP_` et `ARTIMP` sont refusés.
- **Modification d'un article :**
  - Code conforme : préfixe affiché, suffixe modifiable.
  - Ancien code non conforme : il est affiché en lecture seule et **conservé**. Une case « Mettre ce code en conformité » permet une recodification explicite.
  - Changement de type : un code conforme au nouveau type est exigé.
- **Dépendances :** les demandes, commandes, mouvements et historiques référencent les articles par identifiant. Changer un code ne casse aucune relation, ce que vérifie un test.
- **Correction au passage :** la modification d'un article ne contrôlait pas l'unicité du code. Un doublon provoquait une erreur technique ; il est maintenant refusé avec un message.

### 2.4 Codes des types d'articles (complément E5, validé après le premier rapport)

**État des lieux**
- **Création :** `unique:type_articles` seulement, aucun format.
- **Modification :** aucun contrôle d'unicité (un doublon provoquait une erreur technique).
- **Base :** la colonne `type_articles.code` est déjà unique ; aucune migration n'est nécessaire.

**Codes actuellement enregistrés**
- La seule base accessible ici est `gestok_test` (base de test, vidée à chaque exécution de la suite), et elle ne contient aucun type. Les types créés par les tests (`TYP-00001`…) sont conformes.
- **Les bases réelles n'ont pas pu être examinées.** La nouvelle commande, **en lecture seule**, le permet :

```bash
php artisan gestok:types-articles:codes-non-conformes --csv=types_non_conformes.csv
```

Elle liste chaque code non conforme avec la raison (espace, underscore, minuscules, caractère non autorisé, tiret en bord, longueur), le nombre d'articles du type et le nombre d'articles portant son préfixe. Elle signale aussi les codes identiques à la casse ou aux espaces près. Elle ne modifie rien.

**Règle commune** (`CodificationArticle::MOTIF_SEGMENT`, partagée par le code du type et le suffixe de l'article)
- Format : `^[A-Z0-9](?:[A-Z0-9-]*[A-Z0-9])?$`, 50 caractères au plus pour un code de type.
- Saisie normalisée : espaces de bord retirés, lettres passées en majuscules.
- Unicité : types archivés compris (même portée que l'ancienne règle `unique:type_articles`).

**Création d'un type :** le code est validé par `CodificationArticle::validerCodeType()`.

**Modification d'un type**
- **Code renvoyé à l'identique** (même ancien et non conforme) : conservé tel quel, aucune transformation silencieuse.
- **Nouveau code :** format et unicité contrôlés, y compris contre les autres types.
- **Verrou de cohérence :** si le code actuel est conforme et que des articles portent son préfixe (`ARTIMP_…`), le code n'est plus modifiable. Sinon, ces codes d'articles deviendraient incohérents. Le champ est en lecture seule et le serveur refuse.
- **Régularisation d'un ancien code non conforme :**
  - elle est explicite : l'utilisateur saisit un code conforme dans la fiche du type, qui affiche un avertissement et la raison de la non-conformité ;
  - elle est journalisée (`Log::notice` : ancien et nouveau code, raison, auteur, nombre d'articles concernés) ;
  - les articles qui portaient l'ancien préfixe **gardent leur code**, l'utilisateur en est averti et peut les mettre en conformité un par un depuis leur fiche.

**Cohérence avec la codification des articles :** `CodificationArticle::construire()` refuse de codifier un article avec un type dont le code n'est pas conforme, par le formulaire comme par requête directe. Tout code d'article produit est donc formé de deux segments conformes, séparés par `_`.

**Aucune migration :** les structures existantes suffisent, et la journalisation passe par le journal applicatif déjà configuré.

## 3. Règles métier réutilisées (inchangées)

- Politiques `DemandePolicy` (`update`, `soumettre`, `decider*`, `livrer`, `confirmerReception`, `accepterQuantites`, `delete`).
- Capacités `preparer-commandes`, `soumettre-commandes`, `valider-commandes`, `receptionner-commandes`, `supprimer-commandes` et `acceder-commandes`.
- Décision 3.6 (soumission et validation par deux personnes différentes).
- Q2 (modification seulement « En préparation »).
- C1 (aucun accès du Validateur commande au contenu d'une commande en préparation).
- Journal des commandes en ajout seul (lot C).
- Affichage flash `accompagnement` (A1).
- Format des dates (A2).

## 4. Fichiers

### Créés

- `app/Interface/ActionsDemande.php` et `app/Interface/ActionsCommande.php` : actions disponibles (E1.3, E3).
- `app/Articles/CodificationArticle.php` : règle de codification (E5), y compris celle des codes de types (complément).
- `app/Console/Commands/CodesTypesArticlesNonConformes.php` : état en lecture seule des codes de types non conformes (complément E5).
- `resources/views/partials/zone-actions.blade.php` : présentation commune des boutons.
- `resources/views/commandes/partials/actions.blade.php` (zone d'actions du détail), `ligne.blade.php` (ligne commune aux onglets), `reception.blade.php` et `rejet_modal.blade.php` (fenêtres partagées).
- `resources/views/articles/partials/champ_code.blade.php` : préfixe et suffixe.
- `tests/Feature/LotE/LotEActionsEtMessagesTest.php` (6 tests), `LotEOngletsCommandesTest.php` (4), `LotECodificationArticlesTest.php` (5) et `LotECodesTypesArticlesTest.php` (7, complément).
- `docs/RAPPORT_LOT_E_GESTOK.md`.

### Modifiés

- `app/Http/Controllers/CommandeController.php` : onglets dans `index`, message dans `store`.
- `app/Http/Controllers/ArticleController.php` : codification dans `store` et `update` ; `edit` conserve le type actuel même archivé.
- `app/Models/Commande.php` : `ongletSuivi()` et `scopeRejeteeActuellement()`.
- `app/Http/Controllers/TypeArticleController.php` : validation du code à la création et à la modification, verrou de cohérence, régularisation journalisée (complément E5).
- `resources/views/type_articles/create.blade.php` et `edit.blade.php` : aide à la saisie, avertissement pour un ancien code non conforme, code verrouillé affiché en lecture seule.
- `resources/views/demandes/show.blade.php` (zone d'actions déplacée) et `demandes/partials/actions_decision.blade.php` (toutes les actions, présentation homogène).
- `resources/views/commandes/index.blade.php` (onglets, rejet), `commandes/show.blade.php` (zone d'actions déplacée) et `commandes/partials/decision.blade.php` (ne garde que le motif du rejet en cours).
- `resources/views/articles/create.blade.php` et `edit.blade.php` : champ de code préfixé et `data-code` sur les types.
- `tests/Feature/LotsAD/LotAErgonomieTest.php` : deux assertions précisées. Le propriétaire voit désormais « Modifier » dans le détail (E1.3) ; le test vérifie toujours l'absence de **toute décision**.

## 5. Migrations

**Aucune migration créée.** Les structures existantes suffisent :
- `historique_commandes` (lot C) pour les onglets ;
- `type_articles.code` (unique) et `articles.code` (unique) pour la codification.

Rappel : la migration du lot C `2026_12_14_000001_creer_le_journal_des_commandes` reste à appliquer au déploiement si ce n'est pas déjà fait.

## 6. Tests

- **Tests du lot E :** 22 tests, 326 assertions, tous réussis :
  - E6.1 et E6.2 : 6 tests (position et homogénéité, Livrer et réception dans les détails, validation et rejet dans la liste et le détail, accès directs refusés, message de création et absence en cas d'échec) ;
  - E6.3 : 4 tests (sans décision, validée, rejetée, rejetée puis resoumise, historique, Gestionnaire, Validateur, Consultant et Demandeur) ;
  - E6.4 : 5 tests couvrant les cas 1 à 10 ;
  - complément sur les codes de types : 7 tests.
    - création conforme et normalisation ;
    - codes refusés : vide, espace, underscore, tiret en bord, accent, caractère spécial, plus de 50 caractères, doublon y compris archivé et à la casse près ;
    - unicité à la modification ;
    - ancien code conservé ;
    - régularisation explicite et journalisée, articles non réécrits ;
    - verrou du code, en lecture seule à l'écran et refus serveur ;
    - codification refusée pour un type non conforme puis acceptée après régularisation ;
    - commande d'état en lecture seule.
- **Suite complète** (`php artisan test`, `gestok_test`), après le complément : **967 tests, 965 réussis, 2 échecs**, 7 207 assertions, environ 195 s. Avant le complément : 960 tests, 958 réussis.
- Les 2 échecs sont **les mêmes échecs historiques** que la référence (945 tests, 943 réussis) : `Auth\AuthenticationTest::test_users_can_logout` et `ExampleTest::test_the_application_returns_a_successful_response`.
- **Aucun nouvel échec.**
- **Autres contrôles :** 171 vues compilées, toutes valides (`php -l`). Routes et middlewares inchangés. `git diff --check` sans remarque.

## 7. Points à confirmer ou restant à traiter

Les points 1 à 3 ont été **validés** après le premier rapport.

1. **Onglet « Rejetées » du Validateur commande.** La règle C1 lui interdit tout accès au contenu d'une commande en préparation, et une commande rejetée est en préparation. Son onglet présente donc un **résumé de la décision** : numéro, fournisseur, date, auteur et motif, **sans lien vers le détail** (qui reste en 403). Le Gestionnaire voit la ligne complète. À confirmer ; sinon, il faudrait assouplir C1 pour les commandes rejetées.
2. **Quatrième onglet « En préparation »**, réservé au Gestionnaire et au SuperAdmin, pour les brouillons jamais soumis. Sans lui, ces commandes disparaîtraient de la liste. À confirmer.
3. **Format du suffixe** : `A-Z`, `0-9` et tirets intérieurs, sans underscore. À confirmer.
4. **Codes des types d'articles** : traité par le complément (§ 2.4). Reste à faire, côté exploitation : lancer la commande d'état sur la base réelle et régulariser explicitement les codes éventuellement non conformes, depuis la fiche de chaque type.
5. **« Retour »** reste dans l'en-tête du détail (navigation), hors de la zone d'actions, pour éviter un doublon.
6. **« Supprimer »** (archivage) est désormais accessible dans les détails pour le SuperAdmin, avec la même confirmation et la même route que la liste.
7. Rappel du lot A à D : `ArticleController::miseRebut` ne bénéficie toujours ni de transaction ni de verrou (hors périmètre).

## 8. Déploiement (à exécuter par l'exploitant, après sauvegarde ; non exécuté ici)

Le lot E n'ajoute aucune migration. Si la migration du lot C n'est pas encore appliquée, suivre `docs/PROCEDURE_MISE_A_JOUR_GESTOK.md`.

```bash
php artisan gestok:verifier-prerequis
```

```bash
php artisan gestok:types-articles:codes-non-conformes
```

```bash
php artisan migrate:status
```

```bash
php artisan migrate
```

La commande `php artisan migrate` ne sert que si une migration est en attente, et doit être lancée **après sauvegarde et autorisation**. Ensuite :

```bash
php artisan optimize:clear
```

```bash
php artisan view:cache
```

## 9. Recette manuelle

1. **Détail d'une demande** (demandeur, puis Supérieur, Gestionnaire, Valideur final) : les boutons apparaissent **sous** le tableau des articles, de taille identique ; sur mobile, ils s'empilent en pleine largeur.
2. **Gestionnaire, demande « En attente livraison » :** le bouton « Livrer » figure dans le détail ; après la livraison, il disparaît et le demandeur voit « Confirmer la réception ».
3. **Commande soumise, avec le Validateur commande :** les icônes Valider et Rejeter sont présentes dans la liste ; Valider et Rejeter dans le détail. Rejeter depuis la liste ouvre la fenêtre de motif et refuse un motif vide. La commande passe dans « Rejetées ».
4. **Gestionnaire :** l'onglet « Rejetées » contient la commande avec le badge, le motif apparaît dans le détail. Corriger la commande et la soumettre à nouveau : elle revient dans « À traiter » pour le Validateur ; l'historique contient le rejet puis la nouvelle soumission.
5. **Commande validée, avec le Gestionnaire :** « Réceptionner » est disponible dans la liste et dans le détail (même fenêtre).
6. **Création d'une commande :** le message « Pour ajouter les articles à votre commande… » apparaît sous « Commande créée ». Une création en erreur n'affiche pas ce message.
7. **Création d'un article :** choisir le type ARTIMP, le préfixe `ARTIMP_` s'affiche ; saisir `001`, le code final est `ARTIMP_001`. Changer de type : le préfixe suit. Un suffixe vide ou un doublon est refusé.
8. **Modification d'un article ancien** (code non conforme) : le code reste inchangé tant que la case de mise en conformité n'est pas cochée ; changer le type impose un nouveau code.
9. **Types d'articles :**
   - Créer un type avec `art imp` : refusé. Avec `artimp` : enregistré `ARTIMP`.
   - Ouvrir un type dont des articles portent le préfixe : le code est en lecture seule.
   - Sur un type à code ancien non conforme : l'avertissement s'affiche, la création d'un article de ce type est refusée ; après saisie d'un code conforme, la création fonctionne et le journal applicatif contient la régularisation.

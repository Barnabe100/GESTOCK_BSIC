# GESTOK : validateurs par entité, remplaçants temporaires, présentation des tableaux de bord, audit des mots de passe initiaux

**Date :** 01/12/2026
**Branche :** `feature/evolution-module-demandes`

---

## 1. État initial

| Élément | Constat |
|---|---|
| Branche | `feature/evolution-module-demandes` |
| HEAD local et distant | `09b55ce`, identiques |
| Worktree | propre : aucune modification non commitée, aucun fichier non suivi, aucune remise (stash) |
| Fichier `.env` | absent du dépôt (seuls `.env.example` et `.env.testing`) |

## 2. Validateurs par entité : au plus deux

### Ce qui existait déjà, et qui est conservé

`DesignationSuperieur` limitait déjà à **deux titulaires** (supérieurs désignés) chaque entité de validation : l'agence, ou le département au siège. Le contrôle était fait côté serveur, sous verrou de l'entité, et chaque changement était historisé.

Un titulaire appartient **par construction** à l'entité, puisque l'entité est déduite de son propre rattachement. Ce contrôle s'appliquait déjà :
- à la création ;
- à l'import ;
- à la modification d'un compte (y compris un changement d'agence ou de département, refusé s'il ferait un troisième titulaire, avec annulation de toute la modification) ;
- à la désactivation (qui retire la fonction).

### Ce qui est ajouté

La limite porte désormais sur les **validateurs possibles**, et pas seulement sur les titulaires. Les validateurs possibles regroupent :
- les titulaires non remplacés ;
- les remplaçants temporaires effectifs ;
- un éventuel intérim antérieur.

`GestionInterims::validateursPossibles` en donne la liste.

Nouveaux contrôles de `DesignationSuperieur::designer` :
- un **intérim antérieur** (autre entité) prévu ou en vigueur **occupe une place** : un deuxième titulaire est alors refusé ;
- une personne qui assure un **remplacement prévu ou en vigueur** ne peut pas devenir titulaire, pour éviter un troisième validateur (`MESSAGE_REMPLACANT_EN_COURS`) ;
- lorsqu'un titulaire **perd sa fonction** (retrait, désactivation, remplacement définitif) ou **change d'entité**, ses remplacements prévus ou en vigueur sont **révoqués**, avec la date et l'auteur.

## 3. Remplaçants temporaires

### Règle appliquée (décision du 01/12/2026)

| Exigence | Mise en œuvre (`GestionInterims::designer`, serveur, sous verrou) |
|---|---|
| Le remplacement vise **un titulaire en fonction** | Sinon refus (`MESSAGE_TITULAIRE`) |
| Remplaçant de la **même agence ou du même département** | Même entité de validation que le titulaire ; sinon refus (`MESSAGE_AUTRE_ENTITE`) |
| Remplaçant **éligible** | Compte actif et non bloqué (`MESSAGE_INELIGIBLE`) ; pas déjà titulaire de l'entité, sinon un troisième validateur ou une place vide (`MESSAGE_DEJA_TITULAIRE`) ; jamais le titulaire lui-même |
| Dates **obligatoires et bornées** | Début et fin obligatoires ; début au plus tôt aujourd'hui ; fin au plus tôt le début |
| **Aucun chevauchement** | Pour un même titulaire et pour un même remplaçant |
| **Historique** | Chaque remplacement est conservé : entité, titulaire remplacé (`remplace_id`), remplaçant, période, motif, auteur, révocation (date et auteur). Rien n'est supprimé. Un compte cité dans un remplacement est désactivé, jamais supprimé |
| **Affectation inchangée** | L'indicateur de supérieur et le rôle `Superieur` du titulaire ne sont jamais modifiés ; le remplaçant ne les reçoit pas |

### Pendant la période

- Le remplaçant **occupe la place** du titulaire. Il voit et décide les demandes de l'entité : liste « Demandes à valider » et menu « Demandes », grâce à la capacité `lister-demandes-superieur` étendue au remplaçant en vigueur, plus la politique `deciderSuperieur`.
- Le titulaire remplacé **ne valide pas** : sa propre entité sort de son périmètre et `estSuperieurHierarchiqueDe` renvoie faux.
- Les demandes soumises pendant la période sont attribuées au titulaire non remplacé, sinon au remplaçant.
- L'entité garde **deux validateurs possibles au plus**.

### À la fin, ou à la révocation

Tout est calculé à chaque requête :
- le titulaire **retrouve automatiquement sa place** ;
- le remplaçant **perd** l'accès à la liste et le droit de décider.

Aucun traitement planifié n'est nécessaire et aucune affectation n'est modifiée.

Si le remplaçant devient inéligible pendant la période (blocage, désactivation, changement d'entité), le remplacement cesse d'être effectif et le titulaire retrouve sa place.

### Règles inchangées

- Ni auto-validation ni auto-rejet : un remplaçant ne décide pas sa propre demande ; un titulaire remplacé ne décide pas la sienne, son remplaçant le peut.
- Désignation et révocation réservées à la gestion des comptes (`gerer-utilisateurs`).
- Aucune route ne permet de modifier les dates : on révoque puis on désigne.

### Changement d'une règle antérieure (à noter)

La règle Q3 § 4.3 voulait un remplaçant **d'une autre entité**, réservé aux entités qui n'avaient qu'un titulaire. Elle est **remplacée** par votre décision : plus aucun intérim de ce type n'est créé.

Les intérims de ce type **déjà enregistrés** restent valables jusqu'à leur fin ou leur révocation, pour ne pas perturber les remplacements existants. Ils occupent une place parmi les deux. Ils sont affichés « Intérim antérieur (autre entité) » et peuvent être révoqués depuis l'écran existant.

**À arbitrer :** faut-il les révoquer immédiatement ?

### Écran

`users/interims.blade.php` reprend la même présentation et la même recherche (Select2). Il propose :
- le choix du **validateur remplacé** (titulaires en fonction) ;
- le choix du **remplaçant** (comptes actifs non titulaires, avec leur entité) ;
- une colonne « Validateur remplacé » dans l'historique.

### Migration

`2026_12_01_000001_ajouter_le_titulaire_remplace_aux_interims` ajoute la colonne facultative `remplace_id` (clé étrangère vers `users`) à `interims_validation`. Aucune donnée existante n'est modifiée. Le retour arrière est prévu.

## 4. Présentation des huit tableaux de bord

| Exigence | Mise en œuvre |
|---|---|
| **Aucun défilement interne** | Plus aucun `table-responsive` ni `overflow` sur les tableaux de bord ; aucune hauteur fixe ; graphiques limités à 220 px de haut, sans défilement |
| **Trois lignes au plus** | Les données transmises sont limitées à 3 lignes par liste (`Indicateurs::APERCU`) ; le total réel est calculé séparément (`totaux`) |
| **« Voir tout (N) »** | Affiché seulement au-delà de 3 éléments, vers la liste **existante** : mes demandes, demandes de l'entité, demandes à valider, demandes du gestionnaire, validation finale, commandes, articles, mouvements, états, utilisateurs, remplaçants. Aucun nouvel écran |
| **Hauteurs harmonisées** | Rangées `row rangee` à cartes de même hauteur ; cartes d'indicateurs d'une ligne à même hauteur ; textes longs tronqués avec infobulle (`tronque`) |
| **Compacité** | Blocs côte à côte (files, graphiques, alertes, décisions, circuit) ; listes compactes dans les cartes étroites ; raccourcis sur deux colonnes ; marges internes resserrées. **Aucun indicateur, graphique, information ou droit supprimé** |
| **Mobile (390 px)** | Cartes empilées ; tableaux présentés en **blocs étiquetés** (chaque ligne devient un bloc « libellé : valeur »), donc ni défilement ni débordement |
| **Identité visuelle** | Mêmes couleurs, typographie, icônes, navigation et composants Bootstrap ; seule la disposition change |

### Contrôle en navigateur

Banc local `gestok_test` avec plus de trois éléments par liste. Playwright mesure les huit profils à 1366 px et à 390 px.

| Profil | Hauteur à 1366 px | Hauteur à 390 px | Résultat (les deux largeurs) |
|---|---|---|---|
| Demandeur | ~1 100 px | ~2 650 px | OK |
| Supérieur | 1 216 px | 2 906 px | OK |
| Gestionnaire | 1 680 px | ~4 400 px | OK |
| Consultant | 1 181 px | 2 736 px | OK |
| Admin | 880 px | 2 035 px | OK |
| SuperAdmin | 1 340 px | 2 753 px | OK |
| ValidateurDemande | 1 203 px | 2 702 px | OK |
| ValidateurCommande | 934 px | 2 219 px | OK |

À chaque fois : aucun débordement horizontal, aucune zone de défilement interne, aucun tableau plus large que sa carte, hauteurs égales sur chaque rangée, 3 lignes au plus, aucune erreur JavaScript.

## 5. Audit des variables de mot de passe (audit seul, aucune modification)

### Références trouvées

| Variable | Configuration | Utilisations dans le code |
|---|---|---|
| `GESTOK_MOT_DE_PASSE_INITIAL` | `config/gestok.php` : `mot_de_passe_initial` = `env(...)`, **sans valeur par défaut** | `UsersImport` (mot de passe de chaque compte importé) ; `UserController::import` (garde) ; commande `gestok:mots-de-passe-exposes --appliquer` (rotation) ; 9 fichiers de test (valeurs fictives propres aux tests) |
| `GESTOK_SEED_MOT_DE_PASSE` | `config/gestok.php` : `seed_mot_de_passe` = `env(...)`, **sans valeur par défaut** | `database/seeders/UserSeeder.php`, appelé par `DatabaseSeeder` ; 2 fichiers de test |

Les deux variables figurent, **vides**, dans `.env.example`. Aucun fichier `.env` n'est suivi par Git. Aucune autre référence (contrôleurs, modèles, services, scripts, documentation) n'existe.

### Analyse

| Question | `GESTOK_MOT_DE_PASSE_INITIAL` | `GESTOK_SEED_MOT_DE_PASSE` |
|---|---|---|
| 1. Fonction | Mot de passe **commun provisoire** attribué : (a) à chaque compte créé par **import** de fichier ; (b) aux comptes renouvelés par la commande de rotation des mots de passe exposés | Mot de passe des **comptes d'installation** créés par `php artisan db:seed` |
| 2. Comptes concernés | Tous les comptes importés ; les comptes détectés par la rotation (ceux qui utilisent encore une valeur exposée saisie par l'opérateur). **Pas** les comptes créés à la main (l'administrateur saisit un mot de passe) | Deux comptes : `superadmin@test.com` et `admin@test.com` |
| 3. Rôles | Ceux du fichier d'import (contrôlés par `attribuerRoles` : Demandeur, Superieur, etc., selon les droits de l'importateur) ; tout rôle pour la rotation | **SuperAdmin + Demandeur** et **Admin + Demandeur** |
| 4. Comptes réels ou démonstration | **Comptes réels** du personnel | **Comptes réels et privilégiés** d'une installation neuve, malgré leurs adresses génériques `@test.com` |
| 5. Obligatoire | Oui pour importer et pour appliquer la rotation ; non pour le reste de l'application | Oui pour `db:seed` (`UserSeeder`) ; non pour le fonctionnement courant |
| 6. Si elle est vide | Import **refusé avant toute création** (message sans secret) ; rotation `--appliquer` refusée (la simulation reste possible) | `db:seed` s'arrête sur `UserSeeder` (`RuntimeException`), après la création des rôles et permissions ; aucun compte créé |
| 7. Valeur par défaut dans le code | Aucune | Aucune |
| 8. Valeurs différentes possibles | **Oui**, elles sont indépendantes ; elles devraient être différentes | Idem |

### 9. Risques de sécurité

**`GESTOK_MOT_DE_PASSE_INITIAL` :**
- **Mot de passe partagé :** tous les comptes d'un import reçoivent le même mot de passe provisoire jusqu'à leur première connexion. Le changement est forcé (`force_password_change`), mais un collègue qui connaît la valeur peut se connecter avant le titulaire du compte.
- **Validité dans le temps :** la valeur reste dans `.env` et sert à tous les imports suivants.
- **Robustesse :** aucune règle de complexité n'est vérifiée sur la valeur configurée. La création manuelle exige 8 caractères, le changement personnel 12 caractères avec complexité.

**`GESTOK_SEED_MOT_DE_PASSE` :**
- **Comptes très privilégiés :** il donne accès à un SuperAdmin et à un Admin dont les adresses sont connues (`@test.com`).
- **Persistance :** la valeur reste dans `.env` après l'installation.
- **Relance du seeder :** `firstOrCreate` sur l'adresse ne modifie pas un compte existant, ce qui limite le risque.

**Communs aux deux variables :**
- **Fuite de fichier :** fuite du `.env` (sauvegarde, copie, droits de fichier) ou du cache de configuration (`php artisan config:cache` écrit les valeurs **en clair** dans `bootstrap/cache/config.php`).
- **Aucune exposition constatée dans le code :** les valeurs ne figurent dans aucun journal, réponse ou message d'erreur. La commande de rotation journalise des identifiants seulement, et les valeurs exposées sont saisies de façon masquée.

### 10. Procédures recommandées (à valider ; rien n'a été modifié)

**Installation neuve :**
1. Fixer deux valeurs **différentes**, longues et aléatoires, dans `.env`, jamais dans `.env.example` ni dans Git.
2. Lancer `php artisan db:seed`.
3. Se connecter aux deux comptes et changer leur mot de passe (c'est imposé).
4. **Vider** ensuite `GESTOK_SEED_MOT_DE_PASSE`.
5. Envisager de créer des comptes nominatifs et de désactiver les comptes `@test.com`.

**Installation existante :**
1. Ne jamais relancer `db:seed` en production sans nécessité.
2. Vérifier que `GESTOK_SEED_MOT_DE_PASSE` est vide.
3. Changer `GESTOK_MOT_DE_PASSE_INITIAL` après chaque campagne d'import, ou le vider entre deux imports.
4. Si `config:cache` est utilisé, le régénérer après chaque changement et protéger `bootstrap/cache`.
5. Utiliser `gestok:mots-de-passe-exposes` (simulation d'abord) pour repérer les comptes qui n'ont jamais changé une valeur connue.

**Améliorations possibles, non réalisées (à valider) :**
- contrôle de complexité de la valeur initiale ;
- avertissement si `GESTOK_SEED_MOT_DE_PASSE` reste rempli en production ;
- délai d'expiration du mot de passe provisoire.

## 6. Fichiers modifiés et migration

**Créés :**
- `database/migrations/2026_12_01_000001_ajouter_le_titulaire_remplace_aux_interims.php` ;
- `resources/views/tableaux-de-bord/partials/voir-tout.blade.php` ;
- `tests/Feature/Validateurs/ValidateursEtRemplacementsTest.php` ;
- `tests/Feature/TableauxDeBord/PresentationCompacteTest.php` ;
- ce rapport.

**Modifiés, validateurs et remplaçants :**
- `app/Services/GestionInterims.php` : réécrit, interface publique conservée ; seule la signature de `designer` change ;
- `app/Services/DesignationSuperieur.php` ;
- `app/Models/InterimValidation.php` ;
- `app/Models/User.php` : titulaire remplacé exclu ;
- `app/Autorisation/Capacites.php` : `lister-demandes-superieur` étendue au remplaçant en vigueur ;
- `app/Policies/UserPolicy.php` : historique de remplacement conservé ;
- `app/Http/Controllers/InterimValidationController.php` ;
- `app/Http/Controllers/DemandeController.php` : attribution du supérieur ;
- `resources/views/users/interims.blade.php` ;
- `resources/views/partials/public/sidebar.blade.php` : lien « Demandes » selon la capacité.

**Modifiés, tableaux de bord :**
- `app/TableauxDeBord/Indicateurs.php` et `Administration.php` ;
- les 8 espaces `Espaces/*.php` ;
- `resources/views/dashboard.blade.php` (styles compacts) ;
- les 8 vues `tableaux-de-bord/*.blade.php` et les vues partielles `circuit`, `decisions`, `remplacements`.

**Tests adaptés à une règle changée ou à la présentation :**
- `Consolidation/DoubleValidateurSuperieurTest` (2 tests) et `Interims/RechercheRemplacantsTest` : nouvelle règle de remplacement ;
- `TableauxDeBord/IndicateursDemandesTest` et `IndicateursStocksCommandesTest` : 3 lignes affichées, avec le total vérifié.

**Test daté corrigé :** `Consolidation/DoubleComptageStockTest::test_article_avec_stock_initial_parametre`.
- **Symptôme :** il échoue depuis le 01/12/2026, y compris sur `09b55ce` sans modification (vérifié sur une copie séparée).
- **Cause :** il interroge les états de novembre avec un article créé « aujourd'hui ».
- **Correction :** son horloge est figée au 30/11/2026. Aucune attente n'est modifiée.

## 7. Tests

Base `gestok_test` uniquement ; la configuration de PHPUnit a été vérifiée.

| Fichier | Tests | Couverture |
|---|---|---|
| `Validateurs/ValidateursEtRemplacementsTest` | 13 | Deux validateurs par agence et par département acceptés, le troisième refusé (service et formulaire) ; validateur d'une autre entité refusé ; remplaçant de la même entité accepté, il prend la place ; autre entité, déjà titulaire, bloqué ou désactivé : refusés ; intérim antérieur occupant une place ; fin et expiration : restauration automatique ; remplacement à venir ; chevauchements ; historique et révocation à la perte de fonction ; remplaçant devenu inéligible ; auto-validation et auto-rejet ; accès directs aux routes |
| `TableauxDeBord/PresentationCompacteTest` | 4 | Huit profils : 3 lignes au plus, « Voir tout » vers les listes existantes, listes accessibles avec les droits existants, aucun `table-responsive`, `overflow` ni hauteur fixe, rangées harmonisées, données limitées et totaux réels, indicateurs conservés |

| Exécution | Résultat |
|---|---|
| Tests ciblés (validateurs, remplaçants, intérims, tableaux de bord) | Tous réussis : 13 + 4 nouveaux tests ; 15 tests des validateurs existants ; 44 tests des tableaux de bord |
| Référence communiquée (commit `09b55ce`) | 842 réussis, 2 échecs historiques (844 tests) |
| Suite complète après les évolutions | **859 réussis, 2 échecs** (861 tests, 5 745 assertions) |
| Migration | Application, retour arrière et réapplication vérifiés sur `gestok_test` |

**Écarts avec la référence :**
- **+17 tests :** 13 pour les validateurs et les remplaçants, 4 pour la présentation. Aucun test n'est supprimé ni masqué.
- **Deux échecs historiques inchangés,** avec une cause identique :
  - `AuthenticationTest::test_users_can_logout` : ligne 53 ;
  - `ExampleTest` : `/` renvoie 404.
- **Test daté :** `DoubleComptageStockTest` échouait sur `09b55ce` à partir du 01/12/2026 à cause de son horloge (§ 6). Il passe après le figement de son horloge au 30/11/2026, sans aucune attente modifiée.
- **Aucune régression :** demandes, validations, rejets, remplacements existants, commandes, livraisons, réceptions, historiques, alertes.

## 8. Limites et points à arbitrer

| N° | Point |
|---|---|
| L1 | Les intérims antérieurs (autre entité) en vigueur restent honorés jusqu'à leur fin : **faut-il les révoquer** ? |
| L2 | Un remplaçant sans le rôle `Superieur` n'a **pas d'onglet « Supérieur »** sur le tableau de bord, en application de la règle Q1-P1 (onglet = rôle **et** capacités). Il dispose de la liste « Demandes à valider » et du menu. Un onglet pendant la période serait une évolution de Q1-P1, à valider |
| L3 | Aucune modification de dates d'un remplacement : on révoque puis on désigne (traçabilité complète) |
| L4 | Le contrôle de non-chevauchement porte sur les remplacements non révoqués, y compris les intérims antérieurs du même remplaçant |
| L5 | Sur mobile, les tableaux du tableau de bord deviennent des blocs étiquetés : l'information est la même, la forme diffère de l'écran large |
| L6 | Audit des mots de passe : conclusions seulement, aucune modification (votre validation est attendue) |

# GESTOK : remplacements temporaires (décisions A et B) et sécurisation des mots de passe initiaux (décision C)

**Date :** 01/12/2026
**Branche :** `feature/evolution-module-demandes`

---

## 1. État initial de Git

| Élément | Constat |
|---|---|
| Branche | `feature/evolution-module-demandes` |
| HEAD local et distant | `dbc117c`, le commit attendu ; aucun commit ultérieur |
| Worktree | propre : aucune modification non commitée, aucun fichier non suivi |
| Référence de tests | 859 réussis et 2 échecs historiques (861 tests) |

## 2. Décision A : remplacements inter-entités

### Règle appliquée

Un remplacement est **inter-entités** lorsque le compte du remplaçant n'appartient pas à l'entité du remplacement ou à celle du titulaire remplacé. L'appartenance est déterminée par les **rattachements réels** : agence, ou département au siège, selon le type d'entité, jamais d'après un libellé. Cela vaut aussi lorsque le remplaçant n'a aucune entité.

**Le cas couvre :**
- les anciens intérims de la règle Q3 § 4.3 (remplaçant d'une autre entité) ;
- tout remplacement dont le remplaçant a changé d'entité depuis sa désignation.

**Effet immédiat dans le code :** un remplacement inter-entités, même pas encore révoqué, ne donne **plus aucun droit**. Il n'ouvre ni périmètre, ni liste, ni décision, ni onglet, et n'occupe aucune place parmi les deux validateurs. Le titulaire conserve donc ses droits. Dans l'écran des remplaçants, ce remplacement apparaît « Sans effet : inter-entités ».

### Mise en conformité : `php artisan gestok:remplacements-inter-entites`

| Mode | Comportement |
|---|---|
| Simulation (par défaut) | Liste les remplacements inter-entités **encore actifs** (en vigueur ou à venir, non révoqués) ; aucune modification |
| `--appliquer --par=<e-mail>` | Exige un auteur actif, non bloqué et autorisé à gérer les utilisateurs, puis une **confirmation**. Révoque sous verrou, après une nouvelle vérification de chaque remplacement, en enregistrant la **date**, l'**auteur** et le **motif** « Mise en conformité avec la règle d'appartenance à la même entité. ». Une ligne est écrite dans le journal (identifiants seulement) |

**Garanties :**
- aucune suppression ;
- remplacements **terminés** et révocations antérieures **non modifiés** ;
- affectations permanentes inchangées ;
- **idempotence :** une seconde exécution ne trouve plus rien et ne modifie aucun historique.

### Nombre de remplacements identifiés et révoqués

| Base | Identifiés | Révoqués |
|---|---|---|
| Production | **Non connu** : aucune intervention sur la production. Lancer d'abord la simulation, puis `--appliquer` avec votre autorisation explicite | — |
| Banc local fictif (`gestok_test`) | 2 (intérims antérieurs Koudougou → Bobo-Dioulasso et Koudougou → Kaya) | 2 ; seconde exécution : 0 |

Le motif de révocation est conservé grâce à une nouvelle colonne facultative `motif_revocation` (migration `2026_12_01_000002`). Les révocations automatiques d'un titulaire qui perd sa fonction enregistrent elles aussi leur motif.

## 3. Conservation des historiques

| Garantie | Mise en œuvre |
|---|---|
| Rien n'est supprimé | Révocation uniquement |
| Trace de chaque révocation | Date, auteur et motif enregistrés |
| Remplacements passés | Terminés et révocations antérieures inchangés |
| Comptes cités dans un remplacement | Désactivés, jamais supprimés (règle déjà en place) |
| Contrôle | Comparaison avant et après une seconde exécution : identique |

## 4. Décision B : accès temporaire à l'espace Supérieur

**Exception contrôlée.** `Espaces::autorise('superieur')` accepte un utilisateur sans le rôle `Superieur` seulement si un **remplacement effectif** existe à la date de la requête :
- remplacement officiellement enregistré, non révoqué et dans sa période ;
- remplaçant de la même entité, actif et non bloqué ;
- titulaire toujours en fonction dans cette entité.

La capacité `lister-demandes-superieur` reste exigée, comme pour tout espace.

**Aucun rôle permanent n'est attribué.**

**Onglets et priorité :**
- la règle générale (rôle **et** capacités) est inchangée pour tous les autres espaces ;
- l'ordre de priorité n'est pas modifié. Un Demandeur remplaçant voit donc l'espace Supérieur en principal pendant la période ; un Gestionnaire remplaçant garde son espace Gestionnaire en principal, avec un onglet Supérieur ;
- un SuperAdmin n'obtient toujours aucun espace métier sans le rôle correspondant.

**Périmètre exact :**
- pour un utilisateur sans rôle `Superieur`, `User::filtrerEntitesDeValidation` ne retient **que** l'entité du titulaire remplacé, jamais d'autre agence ou département ;
- la liste, la file, les indicateurs, le circuit (et ses cases), les décisions et les liens directs passent par ce périmètre et par les politiques existantes.

**Contrôles serveur :**
- route `/dashboard?espace=superieur` ;
- liste `demandes-a-valider` (capacité) ;
- fiche (`peutVoirDemande`) ;
- validation et rejet (`deciderSuperieur`) : demande d'une autre entité refusée, sa propre demande refusée ;
- le titulaire remplacé ne décide pas pendant la période.

**Fin ou révocation :** rien n'est planifié, tout est recalculé à chaque requête.
- L'onglet disparaît.
- `?espace=superieur` et la liste renvoient 403.
- Un compte bloqué est déconnecté.
- Le titulaire retrouve ses droits.

**Affichage :** le périmètre indique « Agence X (remplacement temporaire officiel de NOM, jusqu'au …) ». Un titulaire remplacé voit « aucun : vous êtes remplacé jusqu'au … ».

## 5. Contrôles de sécurité réalisés (tests)

**Remplacements :**
- inter-entités actif révoqué ; à venir révoqué ; terminé conservé ; conforme conservé ;
- seconde exécution sans effet ;
- auteur absent ou non autorisé refusé ; refus de confirmation sans effet ;
- droits du remplaçant retirés et du titulaire restaurés ;
- affichage « Sans effet » et du motif.

**Accès Supérieur :**
- onglet visible pendant la période ; accès refusé avant la période, après la révocation, après la fin et pour un compte bloqué ;
- autre entité refusée ; seulement les demandes de l'entité remplacée ;
- validation dans le périmètre autorisée ; hors périmètre refusée ; auto-validation et auto-rejet refusés ;
- titulaire remplacé exclu ; restauration à la fin ;
- multirôles (Gestionnaire, Consultant) et SuperAdmin inchangés.

## 6. Décision C : sécurisation des deux variables

| Exigence | Mise en œuvre |
|---|---|
| Deux fonctions, deux secrets | `App\Comptes\SecretsInitiaux::motDePasseInitial()` (import et rotation) et `motDePasseSeed()` (seeder). Jamais l'une à la place de l'autre, aucune valeur par défaut |
| Contrôle à l'usage, jamais au démarrage | Appel uniquement par l'import, la rotation `--appliquer` et `UserSeeder` |
| Variable vide ou absente | Refus avec un message explicite (import : message existant conservé) |
| Longueur et complexité | Au moins 12 caractères, une majuscule, une minuscule, un chiffre, un caractère spécial, aucun fragment prévisible (`password`, `motdepasse`, `gestok`, `bsic`, `azerty`, `qwerty`, `admin`, `123456`, `changeme`) |
| Secrets identiques | Refusés lorsque les deux variables sont renseignées (comparaison `hash_equals`) |
| Aucune exposition | Messages sans la valeur ; vérifié sur les journaux (tous les messages écoutés), les réponses HTTP, la session et la sortie de la commande |

**Seeder privilégié (`UserSeeder`) :**
- contrôle du secret **avant** toute création ;
- `firstOrCreate` sur l'adresse : **ni doublon**, ni réinitialisation du mot de passe, ni réactivation ou déblocage d'un compte existant ;
- rôles attribués **seulement à la création**, ce qui corrige l'ancien `assignRole` qui réattribuait les rôles d'un compte existant ;
- journal de création ou de non-modification (adresse seulement) ;
- en production, `db:seed` exige déjà une confirmation explicite ou `--force` (Laravel) ;
- procédure d'installation inchangée.

**Import :**
- refus d'une configuration vide, faible ou réutilisée, avant toute création ;
- empreinte (`Hash::make`) propre à chaque compte ;
- changement obligatoire à la première connexion conservé ;
- aucun secret dans la réponse ni dans les journaux.

**Rotation :** `gestok:mots-de-passe-exposes` reste fonctionnelle. L'application refuse un secret faible ou réutilisé, sans en afficher la valeur.

**Configuration mise en cache :** `config:cache` écrit les secrets **en clair** dans `bootstrap/cache/config.php`. Ce fichier n'est pas chiffré ; il est ignoré par Git et se trouve hors de la racine web. Les bonnes pratiques sont documentées : droits restreints, régénération après rotation, `APP_DEBUG=false`.

**Documentation :** `docs/INSTALLATION_SECRETS.md`, avec un renvoi depuis `README.md`. Elle couvre :
- les différences entre les deux variables et les cas où elles sont obligatoires ;
- la génération de deux secrets et leur emplacement dans le `.env` ;
- les précautions Git et le cache de configuration ;
- l'installation neuve et existante, la rotation et les comptes privilégiés.

`.env.example` reste vide pour les deux variables, ce qui est vérifié par un test. Aucune valeur réelle n'est versionnée : les tests utilisent des valeurs fictives.

## 7. Fichiers modifiés et migration

**Créés :**
- `database/migrations/2026_12_01_000002_ajouter_le_motif_de_revocation_aux_interims.php` (colonne facultative ; aucune donnée modifiée ; retour arrière prévu) ;
- `app/Console/Commands/MettreEnConformiteRemplacements.php` ;
- `app/Comptes/SecretsInitiaux.php` et `app/Comptes/SecretInvalide.php` ;
- `docs/INSTALLATION_SECRETS.md` et ce rapport ;
- tests `Validateurs/RemplacementsConformiteEtAccesTest.php` et `Lot1/SecretsInitiauxTest.php`.

**Modifiés :**
- **remplacements :** `app/Services/GestionInterims.php`, `app/Services/DesignationSuperieur.php`, `app/Models/InterimValidation.php`, `app/Models/User.php` ;
- **tableaux de bord :** `app/TableauxDeBord/Espaces.php`, `Espaces/Superieur.php`, `Administration.php` ;
- **vues :** `resources/views/tableaux-de-bord/superieur.blade.php`, `resources/views/users/interims.blade.php` ;
- **secrets :** `database/seeders/UserSeeder.php`, `app/Imports/UsersImport.php`, `app/Http/Controllers/UserController.php`, `app/Console/Commands/ControlerMotsDePasseExposes.php` ;
- `README.md` (renvoi).

**Tests adaptés à la décision A :** l'intérim inter-entités ne donne plus de droit.
- `Consultant/N01VisibiliteDemandesTest` : l'intérim sur une autre agence n'ouvre plus la visibilité ;
- `Validateurs/ValidateursEtRemplacementsTest` : « l'intérim inter-entités est sans effet » remplace « occupe une place » ;
- `TableauxDeBord/IndicateursDemandesTest`, `IndicateursStocksCommandesTest` et `PresentationCompacteTest` : leurs données utilisent des remplacements de la même entité.

Aucun test n'est supprimé.

## 8. Tests exécutés et résultats

Base `gestok_test` uniquement ; configuration de PHPUnit vérifiée.

| Exécution | Résultat |
|---|---|
| `Validateurs/RemplacementsConformiteEtAccesTest` (nouveau) | 7 réussis |
| `Lot1/SecretsInitiauxTest` (nouveau) | 10 réussis |
| Tests ciblés existants (mots de passe, import, seeder, rotation, intérims, validateurs, tableaux de bord, sécurité, consolidation) | tous réussis |
| Suite complète | **876 réussis, 2 échecs** (878 tests, 5 919 assertions) |
| Migration | appliquée sur `gestok_test` (`migrate:fresh` des tests et banc local) |

## 9. Comparaison avec la référence (859 réussis, 2 échecs)

- **+17 tests réussis :** 7 pour les décisions A et B, 10 pour la décision C. Aucun test supprimé ni masqué.
- **Deux échecs historiques inchangés,** avec une cause identique :
  - `AuthenticationTest::test_users_can_logout` : ligne 53 ;
  - `ExampleTest` : `/` renvoie 404.
- **Aucune régression :**
  - deux validateurs au plus, remplaçant de la même entité, périodes ;
  - droits, non-auto-validation et non-auto-rejet ;
  - tableaux de bord ;
  - demandes, commandes, livraisons et réceptions ;
  - historiques et alertes ;
  - import des utilisateurs et comptes d'installation.

## 10. Limites et points d'attention

| N° | Point |
|---|---|
| L1 | La **mise en conformité de la production** reste à exécuter, avec votre autorisation : `php artisan gestok:remplacements-inter-entites` (simulation), puis `--appliquer --par=<e-mail d'un administrateur>`. En attendant, les remplacements inter-entités sont déjà **sans effet** dans le code |
| L2 | Si `GESTOK_MOT_DE_PASSE_INITIAL` est actuellement faible ou identique à `GESTOK_SEED_MOT_DE_PASSE` en production, les **imports seront refusés** avec un message explicite tant que la valeur n'est pas renforcée (comportement voulu) |
| L3 | Le contrôle d'identité des deux secrets n'a lieu que si les deux sont renseignés. Après l'installation, `GESTOK_SEED_MOT_DE_PASSE` doit être vidé (documenté) |
| L4 | Pendant un remplacement, l'espace Supérieur devient l'espace principal d'un compte dont le rôle de rang le plus élevé est Demandeur ou Consultant (ordre de priorité inchangé) |
| L5 | `config:cache` n'est pas chiffré par Laravel : la protection repose sur les droits du fichier et l'absence de publication (documenté) |

# GESTOK : anomalies finales, fiabilité et conception des tableaux de bord

**Date :** 30/11/2026

**Branche :** `feature/evolution-module-demandes`

**Environnement :** base locale jetable `gestok_test` uniquement, MariaDB 10.11 (3306) et MySQL 8.0.46 (3307). Aucun accès à la production.

**Documents associés :**
- `docs/PROPOSITIONS_TABLEAUX_DE_BORD.md` (audit détaillé et cinq propositions) ;
- `docs/maquettes-tableaux-de-bord/` (maquettes isolées et captures) ;
- `docs/RAPPORT_CORRECTIFS_FINAUX.md` (décisions D1 à D5).

---

## 1. Les quatre anomalies et leur correction

### A. Éligibilité persistante des articles au catalogue

- **Cause :** l'éligibilité était déduite des valeurs **actuelles**. Un prix effacé ensuite retirait l'article du catalogue.
- **Correction :**
  - colonne `articles.parametre_le` : date du **premier** paramétrage complet (prix, stock initial, stock de sécurité) ;
  - elle est posée automatiquement par le modèle `Article` à l'enregistrement, et n'est **jamais effacée** : une tentative de remise à vide est ignorée ;
  - éligibilité (`Article::eligiblesCatalogue()` et `estEligibleCatalogue()`) : non archivé **et** `parametre_le` renseigné.
- **Reprise :** les articles actuellement paramétrés reçoivent la date de leur dernière mise à jour. Un article dont le prix a été effacé **avant** la migration ne peut pas être reconnu : aucune date n'est inventée.
- **Contrôles serveur :** l'ajout et la modification d'une ligne refusent tout article non éligible (`ArticleDemandeController`, déjà en place) ; vérifié par requête directe.

### B. Endpoint `/departements/{id}/services`

- **Cause :** la route appelait `DepartementController::services`, méthode inexistante (erreur 500). Le JavaScript commun lisait en outre un champ `libelle`, alors que le champ réel des services est `nom`.
- **Correction :**
  - `DepartementController::services($id)` : département introuvable donne 404 ; renvoie les services du département triés par nom, **seulement `id` et `nom`** ;
  - `partials/public/scripts.blade.php` lit `service.nom`.
- **Accès :** utilisateurs authentifiés, même périmètre que la route voisine existante `/services/par-departement/{id}`. Un invité est renvoyé vers la connexion.

### C. Onglets « Rejetées » des listes de validation

- **Cause :** les trois listes filtraient sur des statuts (« Rejetée », « Rejetée gestionnaire », « Rejetée validation finale ») que le circuit n'écrit plus.
- **Correction :** nouvelle portée `Demande::rejeteeActuellementPar($action)`, qui retient une demande :
  - **au statut « En préparation »** ;
  - **dont le dernier événement du journal est un rejet de ce niveau.**

  C'est la même définition que le motif actif.

| Liste | Rejets affichés | Périmètre |
|---|---|---|
| Supérieur (`demandesSuperieur`) | `rejet_superieur` | Ses entités de validation et ses remplacements (requête existante) |
| Gestionnaire (`indexGestionnaire`) | `rejet_gestionnaire` | Organisation (inchangé) |
| Validation finale (`validationFinaleIndex`) | `rejet_final` | Organisation (inchangé) |

- **Distinctions respectées :**
  - rejet **actuel** : présent dans l'onglet de son niveau ;
  - demande **corrigée et soumise à nouveau** : quitte l'onglet ;
  - **ancienne décision** : conservée dans l'historique, mais ne fait plus apparaître la demande ;
  - **rejet d'un autre niveau** : dans l'onglet de ce niveau seulement.
- Les anciens statuts ne sont pas réintroduits, et la présentation des onglets est inchangée.

### D. Protection en base contre la suppression physique

- **Faisabilité vérifiée :** oui, par déclencheurs (MySQL et MariaDB). Migration `2026_11_30_000002_proteger_l_origine_des_mouvements_en_base`, classe `App\Support\ProtectionsBase` :

| Déclencheur | Effet |
|---|---|
| `demandes_interdire_suppression_si_mouvements` (avant suppression d'une demande) | Refuse la suppression si un mouvement en provient (origine `DEMANDE`, ou ancien motif exact « Livraison demande N° {id} ») |
| `mouvements_origine_immuable` (avant mise à jour d'un mouvement) | Refuse toute modification d'une origine déjà enregistrée (`source_type`, `source_id`, `reference_source`). Une origine **absente** peut encore être renseignée |

- **Vérification réelle :** `php artisan gestok:verifier-protections-base` lit `information_schema` et répond « présent » ou « ABSENT » (code de sortie 1 s'il en manque).
- **Limites vérifiées, et non supposées :**
  1. **Privilèges.** Sur MySQL 8 avec journalisation binaire, un compte sans SUPER ne peut pas créer de déclencheur si `log_bin_trust_function_creators = 0`. Essai fait : la migration **ne bloque pas** le déploiement et l'écrit dans le journal ; la commande répond « ABSENT » avec le code 1. **En production, la présence doit donc être vérifiée avec cette commande après la migration.**
  2. **Cascades.** Les suppressions en cascade (`users` vers `demandes`) **n'exécutent pas** les déclencheurs. Ce chemin reste couvert par la règle applicative Q9 : un compte porteur de demandes ou de mouvements est désactivé, jamais supprimé (testé).
- **Garanties conservées :**
  - les gardes applicatives (modèles `Demande` et `MouvementStock`) restent actives ;
  - l'anti-double livraison est inchangé ;
  - le motif lisible reste « Livraison demande DEM-AAAA-NNNNNN ».

## 2. Fiabilité des indicateurs existants (présentation inchangée)

Seules les requêtes de `DashboardController` ont été corrigées ; la vue `dashboard.blade.php` n'est pas modifiée.

| Indicateur | Correction |
|---|---|
| Demandes clôturées | Déjà conforme : non archivées, statut « Livrée - Demande clôturée » (libellé réel du statut « Clôturée ») ; vérifié |
| Commandes livrées | Déjà conforme : non archivées, `livraison = 1` ; vérifié |
| Montant des commandes | Commandes archivées exclues |
| Stock critique (compteur et liste) | Articles archivés exclus |
| Articles les plus demandés | Demandes et lignes archivées exclues ; regroupement par article, et non plus par libellé |
| Graphiques mensuels | Année en cours seulement (les mois de toutes les années s'additionnaient) ; archives exclues |

Définitions ambiguës, signalées et non tranchées : questions Q2, Q3, Q5 et Q7 de `PROPOSITIONS_TABLEAUX_DE_BORD.md`.

## 3. Fichiers et migrations

**Migrations ajoutées (2) :**
- `2026_11_30_000001_memoriser_le_parametrage_des_articles.php`
- `2026_11_30_000002_proteger_l_origine_des_mouvements_en_base.php`

**Code créé :**
- `app/Support/ProtectionsBase.php`
- `app/Console/Commands/VerifierProtectionsBase.php`

**Code modifié :**

| Fichier | Modification |
|---|---|
| `app/Models/Article.php` | Anomalie A |
| `app/Models/Demande.php` | Portée `rejeteeActuellementPar`, anomalie C |
| `app/Http/Controllers/DemandeController.php` | Trois onglets « Rejetées » |
| `app/Http/Controllers/DepartementController.php` | Méthode `services` |
| `app/Http/Controllers/DashboardController.php` | Fiabilité des indicateurs |
| `resources/views/partials/public/scripts.blade.php` | Champ `nom` (texte JavaScript seulement, aucun changement visuel) |

**Tests :**
- ajoutés : `tests/Feature/Evolution/AnomaliesFinalesTest.php` (8 tests), `TableauxDeBordFiabiliteTest.php` (4 tests) ;
- complété : `CorrectifsFinauxTransactionsTest.php` (+1 test de reprise de `parametre_le`, et adaptation à la nouvelle dernière migration).

**Documentation :** ce rapport, `PROPOSITIONS_TABLEAUX_DE_BORD.md`, `docs/maquettes-tableaux-de-bord/` (7 fichiers et 5 captures).

## 4. Tests ajoutés

| Sujet | Couverture |
|---|---|
| A | 5 situations (stock positif ; stock devenu nul ; prix effacé par la vraie fenêtre « Stock » ; jamais paramétré ; archivé) ; refus serveur des non éligibles ; date non effaçable ; reprise sur données existantes (rollback puis migration) |
| B | Plusieurs services (triés, seulement `id` et `nom`) ; aucun service ; département inexistant (404) ; invité (connexion) |
| C | Rejet aux trois niveaux : présence dans le bon onglet seulement, sortie après nouvelle soumission, historique conservé ; rejet d'un autre niveau ; périmètre d'un supérieur d'une autre entité ; motif actif égal au dernier rejet |
| D | Déclencheurs présents ; suppression SQL directe refusée (origine `DEMANDE` et ancien motif) ; demande sans mouvement supprimable ; 4 tentatives de modification d'origine refusées ; renseignement d'une origine absente permis ; anti-double livraison ; compte porteur jamais supprimé (cascade) ; commande de vérification |
| Indicateurs | Clôturées et livrées (archives, rejet, en attente, validée non clôturée, commande partielle ou non livrée exclues ; aucun doublon ; cohérence carte / liste) ; montant ; stock critique ; top articles ; graphiques (année, archives) |
| Confidentialité | Consultant sans montant ni nombre d'utilisateurs (données de la vue et HTML) ; demandeur sans stock ni donnée globale |
| Périmètres | Collègue : consultation permise, en préparation comprise ; modification, soumission, validation et rejet refusés ; étranger refusé ; réception confirmée par un collègue, tracée (`reception_par` et journal) |

## 5 et 6. Résultats

| Campagne | MariaDB | MySQL 8 |
|---|---|---|
| Ordre normal | **802 réussis sur 804** | **802 réussis sur 804** |
| Ordre aléatoire | **802 réussis sur 804** | **802 réussis sur 804** |

**Comparaison :** avant cette mission, 789 réussis sur 791. Les **13 tests ajoutés passent** et aucune nouvelle régression n'apparaît.

## 7. Échecs historiques (inchangés, non modifiés)

| Test | Échec |
|---|---|
| `AuthenticationTest::test_users_can_logout` | Comparaison de l'URL de redirection après déconnexion (« Failed asserting that two strings are equal », identique aux missions précédentes) |
| `ExampleTest` | La page d'accueil `/` répond 404 au lieu de 200 (identique) |

Ils relèvent de l'authentification et de la page d'accueil, hors périmètre. **La suite n'est donc pas entièrement réussie.**

## 8 à 11. Audit, propositions, maquettes, indicateurs

Voir `docs/PROPOSITIONS_TABLEAUX_DE_BORD.md` :
- § 1 : audit (12 constats, dont 4 corrigés) ;
- § 3 à 7 : cinq propositions, avec les 11 rubriques demandées et la définition de chaque indicateur ;
- § 8 : sources de données ;
- § 9 : questions métier ;
- § 10 : risques.

**Maquettes** (`docs/maquettes-tableaux-de-bord/`) :
- `index.html` et les cinq pages par rôle ;
- captures dans `captures/` ;
- vérifiées sans débordement horizontal à 1366 px et à 390 px.

**Elles ne sont pas intégrées à l'application.**

## 12. Accès et confidentialité contrôlés

- Toutes les vérifications sont faites **côté serveur**, par requêtes HTTP directes : périmètres des demandes, actions des collègues, réception, onglets « Rejetées » par périmètre, données du tableau de bord du consultant et du demandeur.
- Les règles validées sont inchangées :
  - pas d'auto-validation ;
  - validateurs alternatifs ;
  - remplacements temporaires ;
  - URL par ULID et redirections 302 ;
  - numéros `DEM-AAAA-NNNNNN` ;
  - livraison tout ou rien ;
  - quantités conservées après un rejet ;
  - motifs obligatoires ;
  - journal en ajout seul.

## 13. Limites techniques restantes

1. Les protections en base dépendent des privilèges du serveur de production (§ 1 D) : **à vérifier avec `gestok:verifier-protections-base` après déploiement.**
2. Les cascades SQL ne déclenchent pas les protections en base : la règle applicative Q9 couvre ce chemin.
3. Un article dont le prix a été effacé avant la migration `parametre_le` reste hors catalogue, tant qu'il n'est pas paramétré de nouveau.
4. Constat T7 : le Supérieur et le ValidateurDemande voient encore le tableau de bord global (droits E10 non modifiés) ; question Q6.

## 14. Éléments à valider

- Les **cinq propositions de tableaux de bord**, rôle par rôle.
- Les **questions Q1 à Q7**, notamment Q7 : l'année en cours a été retenue provisoirement pour les graphiques mensuels.
- L'**activation des protections en base en production** : privilèges disponibles, ou acceptation des seules gardes applicatives.

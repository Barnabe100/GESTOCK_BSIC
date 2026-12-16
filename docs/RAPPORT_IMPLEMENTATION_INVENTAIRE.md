# GESTOK : rapport d'implémentation du module Inventaire

| | |
|---|---|
| **Date** | 15-12-2026 |
| **Branche** | `feature/etats-stock-cmup` (base `999ff68`), modifications **non commitées** |
| **Références** | `docs/REEVALUATION_STOCK_INVENTAIRE_FEUILLE_DE_ROUTE.md` (version 2), `docs/RAPPORT_H1_DIAGNOSTIC_STOCK.md`, `docs/AUDIT_FONCTIONNEL_GLOBAL_GESTOK.md` |
| **Guide** | `docs/INVENTAIRE_GUIDE_FONCTIONNEL_ET_TECHNIQUE.md` |
| **Mise à jour** | 16-12-2026 : les décisions I-01 à I-07 ont été tranchées et appliquées. Voir `docs/RAPPORT_CORRECTIONS_FINALES_INVENTAIRE.md` ; ce rapport décrit l'état **avant** ces corrections |

---

## 1. Synthèse

Le module Inventaire est implémenté de bout en bout :
- inventaires général et partiel ;
- comptage avec instantané figé du stock théorique et du stock opérationnel ;
- circuit Brouillon → En comptage → À valider → Validé, avec rejet motivé, reprise, resoumission et abandon ;
- validation atomique et idempotente, qui crée des ajustements signés ;
- régularisation explicite et tracée de la projection ;
- journal en ajout seul ;
- rôles `ControleurStock` et `ValidateurInventaire`, avec non-auto-validation ;
- consultation en lecture seule par le Gestionnaire et le Consultant ;
- interfaces responsives en français.

Aucune divergence historique n'est corrigée automatiquement. Aucun stock ne bouge avant la validation.

**Tests :** 59 tests dédiés, 477 assertions, tous réussis. Suite complète : voir § 6.

---

## 2. Diagnostic préalable du dépôt

| Point | Constat |
|---|---|
| Branche et commit | `feature/etats-stock-cmup`, HEAD `999ff68`, identique à la branche distante. Seuls trois documents non suivis existaient (audit, feuille de route, rapport H1) |
| Évolutions depuis H1 | Aucune dans le code |
| Composants d'inventaire existants | Aucun. Seuls existaient la constante `OrigineMouvement::INVENTAIRE` (sans entité source) et le type `AJUSTEMENT` de l'énumération, jamais produit |
| Réutilisé | Capacités `role_et_permission` ; journal en ajout seul (modèle `JournalCommandes`) ; ULID publics (`AIdentifiantPublic`, `ResoutIdentifiantsPublics`) ; compteur atomique `compteurs_numeros` ; schéma transaction et verrous de la livraison ; composants `x-champ-lecture` et `zone-actions` ; onglets et modales des commandes ; moteur `Valorisation` ; attribution des rôles par la fiche utilisateur (`Role::all()`, journalisée) |
| Risques identifiés | Projection encore modifiable par le paramétrage (C-01, hors périmètre), donc détection à la validation. Rebut non transactionnel (E-01), donc corrigé. Ordres de verrouillage différents entre réception et livraison, donc harmonisés. Attribution implicite par Spatie d'une ability portant le nom d'une permission, donc capacités nommées autrement |

---

## 3. Fichiers

### 3.1 Créés (code)

| Catégorie | Fichiers |
|---|---|
| Migrations (3) | `database/migrations/2026_12_17_000001_creer_le_module_inventaire.php`<br>`database/migrations/2026_12_17_000002_ajouter_le_sens_et_la_ligne_d_inventaire_aux_mouvements.php`<br>`database/migrations/2026_12_17_000003_creer_les_roles_de_l_inventaire.php` |
| Modèles (3) | `app/Models/Inventaire.php`, `app/Models/InventaireLigne.php`, `app/Models/HistoriqueInventaire.php` |
| Services (8) | `app/Inventaires/GestionInventaires.php`, `AnalyseInventaire.php`, `LectureStock.php`, `PlancherComptage.php`, `Perimetre.php`, `JournalInventaires.php`, `NumerotationInventaires.php`, `RefusInventaire.php` |
| Contrôleur et politique | `app/Http/Controllers/InventaireController.php`, `app/Policies/InventairePolicy.php` |
| Form Requests (5) | `app/Http/Requests/Inventaires/CreerInventaireRequest.php`, `EnteteInventaireRequest.php`, `AjouterArticlesRequest.php`, `SaisieInventaireRequest.php`, `MessagesInventaire.php` |
| Vues (7 pages, 12 partiels) | `resources/views/inventaires/` : `index`, `create`, `edit`, `selection`, `comptage`, `show`, `validation` ; `partials/` : `statut`, `erreurs`, `entete`, `recapitulatif`, `lignes`, `historique`, `dernier-rejet`, `choix-articles`, `action-retirer`, `modale-confirmation`, `modale-motif`, `anti-double-clic` |
| Tests (7) | `tests/Feature/Inventaire/` : `OutilsInventaire.php`, `InventaireCreationTest.php`, `InventaireComptageTest.php`, `InventaireCircuitTest.php`, `InventaireValidationTest.php`, `InventaireSecuriteTest.php`, `InventaireNonRegressionTest.php` |

### 3.2 Modifiés

| Fichier | Modification |
|---|---|
| `app/Autorisation/Capacites.php` | Capacités `controler-inventaires`, `decider-inventaires` (rôle ET permission), `consulter-inventaires-valides` (lecture) |
| `app/Providers/AuthServiceProvider.php` | Enregistrement d'`InventairePolicy` |
| `app/Models/MouvementStock.php` | Champs `sens` et `inventaire_ligne_id` ; garde « sens réservé aux ajustements » ; `variation()` |
| `app/Stock/OrigineMouvement.php` | `INVENTAIRE` pointe sur `Inventaire` |
| `app/Etats/Valorisation.php` | Ajustements signés (voir § 4.6) ; causes `ajustement_sans_cout` et `ajustement_inventaire` |
| `app/Etats/EtatsStock.php` | Surplus dans les entrées, manques dans les sorties (quantités, valeurs, listes, stock final) |
| `app/Http/Controllers/ArticleController.php` | Rebut transactionnel, verrouillé, à décrément conditionnel, avec refus d'une date antérieure au comptage |
| `app/Http/Controllers/CommandeController.php` | Réception : verrouillage des articles par identifiant croissant et refus d'une date antérieure au comptage |
| `database/seeders/RolesAndPermissionsSeeder.php` | Permissions et rôles d'inventaire ; SuperAdmin exclu de ces permissions |
| `routes/web.php` | 18 routes `inventaires.*`, protégées par `can:viewAny` et par la politique dans chaque action |
| `resources/views/partials/public/sidebar.blade.php` | Entrée « Inventaires » (`@can('viewAny')`) |
| `resources/views/mouvements/index.blade.php`, `resources/views/tableaux-de-bord/consultant.blade.php` | Libellés « Ajustement + », « Ajustement − » et « Ajustement » |
| `docs/PROCEDURE_MISE_A_JOUR_GESTOK.md` | Note de déploiement des rôles d'inventaire |

### 3.3 Documentation créée

- `docs/INVENTAIRE_GUIDE_FONCTIONNEL_ET_TECHNIQUE.md` ;
- ce rapport ;
- `docs/inventaire-captures/` : 10 captures réalisées sur des données fictives, dont 2 au format mobile.

---

## 4. Règles implémentées

### 4.1 Rôles et accès
- `ControleurStock` (`gerer-inventaires`) et `ValidateurInventaire` (`valider-inventaires`) sont créés par une migration idempotente et par le seeder. Ils sont cumulables et **jamais attribués automatiquement**, SuperAdmin compris.
- Le rôle **et** la permission sont exigés ; une permission seule, un rôle seul ou le rôle SuperAdmin ne suffisent pas (testé).
- Les routes sont protégées deux fois : par le middleware `can:viewAny` et par la politique (`view`, `create`, `piloter`, `decider`) dans chaque action. Une action avec un identifiant numérique est refusée (404) ; une consultation par identifiant numérique est redirigée vers l'adresse ULID.
- **Non-auto-validation :** ni validation ni rejet par quiconque a participé à l'inventaire. La règle est revérifiée sous verrou dans le service.
- **Périmètres :**
  - contrôleur : inventaires créés, renseignés ou soumis par lui ;
  - validateur : inventaires à valider, rejetés et validés ;
  - Gestionnaire et Consultant : inventaires validés, en lecture seule ;
  - l'interface n'affiche que les actions autorisées.

### 4.2 Constitution
- **Général** : articles actifs, plus articles archivés ayant du stock (projection ou registre non nuls).
- **Partiel** : sélection libre, avec recherche ; ajout et retrait avant la soumission ; une ligne comptée n'est jamais retirée.
- **Exclusivité** : contrôle préalable avec un message qui liste les conflits, puis **index unique en base** (`article_engage`) contre les créations simultanées. Les articles sont libérés à la validation et à l'abandon.
- Référence `INV-AAAA-NNNN`, atomique. Période (début ≤ fin) ; libellé et participants facultatifs, en texte libre.

### 4.3 Comptage
- Chaque saisie est un comptage. L'instantané est pris sous verrou de l'article : registre, projection, écart projection/registre, dernier mouvement connu, horodatage, auteur.
- Quantité entière ≥ 0, contrôlée côté serveur. Un champ vide n'est jamais un zéro.
- Correction = nouveau comptage, journalisé avec l'avant et l'après. « Recompter » permet de garder la même valeur.
- Saisie limitée à la période ; période modifiable avant la soumission (journalisée).
- Motif d'écart facultatif et journalisé ; demande de régularisation de projection avec un motif d'au moins 10 caractères.

### 4.4 Circuit
- Brouillon → En comptage → À valider → Validé ; À valider → Rejeté (motif obligatoire) → En comptage (reprise) → À valider (resoumission journalisée comme telle).
- Abandon avec un motif obligatoire depuis tout statut non clos : aucun mouvement, lignes conservées, articles libérés, état définitif.
- Validé et Abandonné sont définitifs : modification refusée par le modèle et par la politique, suppression refusée.

### 4.5 Validation
- Une transaction ; verrous de l'inventaire, puis des lignes, puis des articles par identifiant croissant ; 3 tentatives en cas d'interblocage.
- **Contrôles bloquants avant toute écriture** :
  - registre modifié hors mouvement depuis le comptage ;
  - projection modifiée hors mouvement depuis le comptage ;
  - registre négatif après ajustement ;
  - stock disponible négatif après ajustement.

  Un seul blocage refuse toute la validation, avec la liste des lignes à recompter.
- Écart nul : aucun mouvement. Écart positif : `AJUSTEMENT` « + ». Écart négatif : `AJUSTEMENT` « − ». Chaque mouvement est daté du jour, d'origine `INVENTAIRE`, lié à sa ligne.
- Les mouvements intervenus après le comptage sont pris en compte : l'ajustement applique l'**écart constaté**, et jamais un écart recalculé.
- Projection : même variation que le registre (l'écart historique est conservé), sauf régularisation demandée, auquel cas elle est alignée sur le registre et l'opération est journalisée séparément.
- Idempotence : statut verrouillé, plus contrainte unique `mouvement_stocks.inventaire_ligne_id`.

### 4.6 CMUP
- Règles historiques inchangées (tests existants verts).
- Manque : comme une sortie, CMUP inchangé.
- Surplus : au CMUP courant, inchangé. CMUP inconnu : il reste inconnu (`ajustement_sans_cout` si aucun coût n'existait). Aucune valeur inventée.
- Anciens `AJUSTEMENT` sans sens : toujours ignorés et signalés.
- États : surplus dans les entrées, manques dans les sorties ; note « Ajustements d'inventaire inclus… » ; équation exacte (testée).

### 4.7 Dates
- Réception et rebut refusés s'ils sont datés d'un jour antérieur au comptage d'un article, dans un inventaire non abandonné (en cours ou validé). Le jour même du comptage reste accepté.

### 4.8 Journal
- `historique_inventaires`, en ajout seul : modification et suppression refusées ; écriture refusée hors transaction.
- Chaque événement enregistre l'utilisateur, la date et l'heure, l'opération, les statuts avant et après, l'article, les valeurs avant et après, le motif, la référence de l'inventaire et de la ligne.
- 18 types d'opération : création, en-tête, ajout et retrait d'articles, démarrage, saisie, correction, motif d'écart, demande et retrait de régularisation, soumission, resoumission, rejet, reprise, validation, ajustement créé, régularisation de projection, abandon.

---

## 5. Choix techniques

| Choix | Raison |
|---|---|
| Stock théorique = **registre** (stock initial + mouvements), sur tous les mouvements enregistrés | Cible de la feuille de route (registre = référence). La projection est affichée à côté |
| Contrôle de « fraîcheur » par le **dernier mouvement connu** au comptage | Distingue les mouvements légitimes (pris en compte) des modifications hors mouvement (bloquantes) |
| Exclusivité par colonne `article_engage` unique, NULL une fois l'inventaire clos | Garantie en base, sans verrou global ni table supplémentaire |
| Ajustement : `quantite` positive et `sens` | Compatible avec les sommes existantes (`quantite` toujours positive) ; les anciens ajustements restent sans sens |
| Ajustement daté du jour de la validation | Ordre chronologique respecté ; aucune réécriture du passé |
| Correction = nouveau comptage | « Théorique au moment précis du comptage » : une valeur ressaisie est un nouveau constat |
| Capacités nommées autrement que les permissions | Sinon Spatie accorderait l'accès sur la seule permission, sans le rôle |
| Comptage : formulaire par ligne, plus envoi groupé des seules lignes modifiées | Évite la limite `max_input_vars` de PHP sur un inventaire général volumineux ; fonctionne sans JavaScript |
| Rebut rendu transactionnel ; réception verrouillée par identifiant croissant | Instantanés fiables ; pas d'interblocage avec la validation |

---

## 6. Tests exécutés et résultats

Toutes les exécutions ont eu lieu sur une base de test isolée : `gestok_test` (base locale vidée par les tests). Aucune base réelle n'a été touchée.

| Ensemble | Résultat |
|---|---|
| `tests/Feature/Inventaire` (6 classes) | **59 tests, 477 assertions : tous réussis** |
| Suite complète, état final | **1 048 tests, 8 338 assertions : 1 046 réussis, 2 échecs**. Ce sont les 2 échecs historiques (`AuthenticationTest::test_users_can_logout`, `ExampleTest`), présents avant le module |
| Référence avant le module (lot G) | 989 tests : 987 réussis, 2 échecs historiques (`AuthenticationTest::test_users_can_logout`, `ExampleTest`) |

**Couverture demandée et tests correspondants :**

| Exigence | Tests |
|---|---|
| Création générale ou partielle, sélection, article engagé refusé, archivés avec stock | `InventaireCreationTest` (8) |
| Quantité nulle, positive, négative refusée, écarts exacts, instantané conservé, correction tracée, non compté jamais zéro, période, plancher de dates | `InventaireComptageTest` (9) |
| Soumission complète ou partielle, rejet avec motif, reprise et resoumission, abandon, inventaire définitif | `InventaireCircuitTest` (7) |
| Écart nul, positif, négatif ; refus d'un stock négatif ; double validation ; annulation totale (ligne bloquante, erreur SQL en cours d'écriture) ; auto-validation ; validateur sans saisie ; régularisation de projection ; CMUP ; états | `InventaireValidationTest` (17) |
| Rôles et permissions, migration idempotente, accès direct, périmètres, Gestionnaire et Consultant en lecture seule, menu, journal immuable | `InventaireSecuriteTest` (12) |
| Rebut, réception multi-lignes, liste des mouvements, sens réservé, origine, inventaire général de reprise | `InventaireNonRegressionTest` (6) |
| Livraisons, réceptions, rebuts, CMUP, états PDF et Excel, historique des mouvements | Suite existante complète (L14, Finalisation, Etats, Evolution, etc.) |

Aucun test historique n'a été modifié ni supprimé.

**Incidents rencontrés et corrigés pendant la mise au point :**
1. **Retour arrière de la migration 2.** MySQL et MariaDB suppriment en silence l'index automatique de la clé étrangère `article_id` quand un index commençant par `article_id` est créé. La méthode `down()` échouait donc, ce qui cassait les tests `DatabaseMigrations` (81 échecs). Correctif : recréer un index sur `article_id` avant la suppression, de façon conditionnelle pour permettre plusieurs allers-retours.
2. **Scripts rendus deux fois.** Le gabarit `includes.master` rend deux fois la pile `scripts`. Le garde anti double clic, enregistré deux fois, annulait l'envoi des formulaires de confirmation. Les tests HTTP ne le détectaient pas ; il a été découvert pendant la vérification dans un vrai navigateur. Correctif : chaque script du module s'exécute une seule fois (garde globale) après le chargement du DOM.

**Vérification visuelle.** Elle a été faite sur une instance MariaDB jetable, distincte, dans le dossier temporaire de la session, avec des données fictives ; elle est aujourd'hui arrêtée. Parcours complet dans Chromium : création, comptage, soumission, validation, puis fiche validée avec son historique, sur ordinateur et sur mobile. Les captures sont dans `docs/inventaire-captures/`.

---

## 7. Limites

1. **Paramétrage (C-01) non corrigé.** Le paramétrage peut toujours écraser le stock disponible ou le stock initial (lot H2). L'inventaire ne l'empêche pas, mais **bloque la validation** des lignes concernées et demande un nouveau comptage.
2. **Plancher de dates partiel.** Seul le plancher lié au comptage est en place. Les autres règles D-02 (aucune date future, aucune date antérieure au dernier mouvement, réception postérieure à la commande) relèvent du lot H3.
3. **Registre et mouvements sans date ou futurs.** Le registre de l'inventaire additionne tous les mouvements enregistrés, comme la projection. Les états ignorent les mouvements sans date et ceux postérieurs à la date de fin (rapport H1, AC-14 et AC-15).
4. **Présentation des ajustements dans les états, provisoire.** Ils sont inclus dans les entrées et sorties, avec une note. Une colonne dédiée attend l'arbitrage A-09.
5. **Tableaux de bord.** Le graphique mensuel des entrées et sorties ignore les ajustements. Aucun indicateur d'inventaire n'est encore ajouté.
6. **Pas d'état PDF ou Excel de l'inventaire** (prévu au lot D-01d).
7. **Contrôleurs multiples.** Un contrôleur ne voit que son périmètre (créé, renseigné, soumis), si bien qu'un second contrôleur ne peut pas rejoindre un inventaire créé par un autre (B-07 non retenu, conformément au § 14 de la demande).
8. **Fuseau horaire** de l'application : `UTC`. La date du jour (périodes, plancher, date des ajustements) suit ce fuseau (rapport H1, P-07).

---

## 8. Points restant à traiter et décisions à prendre

| # | Point | Proposition |
|---|---|---|
| I-01 | Motif obligatoire pour tout écart non nul à la soumission ? | Aujourd'hui facultatif, avec un compteur des écarts sans motif. À rendre obligatoire si vous le souhaitez |
| I-02 | Présentation des ajustements dans les états (A-09) | Colonne ou section dédiée |
| I-03 | Participation de plusieurs contrôleurs à un même inventaire (B-07) | Ouvrir les inventaires non clos à tout ControleurStock, si souhaité |
| I-04 | Abandon pendant « À valider » | Autorisé (« tout inventaire non validé »). À restreindre si le validateur doit d'abord rejeter |
| I-05 | Lots H2 (registre central, C-01) et H3 (D-02 complet) | Recommandés avant la généralisation ; l'inventaire général de reprise peut les précéder |
| I-06 | État d'inventaire PDF et Excel ; indicateurs | Lot D-01d |
| I-07 | Fuseau horaire | À fixer avant H3 |

---

## 9. Risques identifiés

| Risque | Niveau | Mesure |
|---|---|---|
| Écrasement du stock par le paramétrage pendant un inventaire | Moyen | Détection et blocage à la validation ; correctif structurel en H2 |
| Inventaire général volumineux (temps de validation, verrous sur de nombreux articles) | Moyen | Une transaction courte ; verrous ordonnés ; à mesurer sur un volume réel |
| Saisie différée (relevé papier) qui fausse l'instantané | Moyen | Règle opérationnelle affichée ; contrôle des mouvements postérieurs ; recomptage possible |
| Absence de validateur distinct | Faible | Au moins deux personnes nécessaires ; documenté dans la procédure de déploiement |
| Protections en base | Faible | L'unicité (exclusivité, un mouvement par ligne) est en base ; le reste repose sur des gardes applicatives, comme le reste de GESTOK |

---

## 10. Contraintes respectées

- Aucune donnée réelle modifiée ; aucune connexion à une base de production.
- Migrations **créées, non exécutées sur une base réelle**. Elles ont été appliquées uniquement par les tests (`gestok_test`) et sur l'instance jetable de vérification visuelle.
- Aucune correction automatique des stocks historiques ; aucun mouvement existant supprimé ni modifié.
- `.env` et la configuration inchangés.
- Aucun commit, aucun push, aucun déploiement.

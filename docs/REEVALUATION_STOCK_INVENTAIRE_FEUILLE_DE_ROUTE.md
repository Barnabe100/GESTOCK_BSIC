# GESTOK : réévaluation intégrée Stock, Mouvements, CMUP et Inventaire, et feuille de route H à L

**Version 2 : consolidation des arbitrages du module Inventaire (15-12-2026).**
**Base :** branche `feature/etats-stock-cmup`, commit `999ff68`, et `docs/AUDIT_FONCTIONNEL_GLOBAL_GESTOK.md`.
**Nature :** document d'analyse, de conception et de planification. Aucun code, aucune migration, aucune donnée ni configuration n'a été modifié.

**Statut de chaque proposition :**
- **[V]** déjà couverte par une règle métier validée (y compris les décisions de la version 2) ;
- **[T]** conséquence technique nécessaire ;
- **[A]** proposition nécessitant encore votre arbitrage (récapitulée au § 10).

### Modifications de la version 2

| Section | Modification |
|---|---|
| § 2 | Registre central **conservé** ; renvois mis à jour ; plancher chronologique adapté à l'instant de saisie du comptage |
| **§ 3** | **Module Inventaire entièrement réécrit et simplifié** : inventaire général ou partiel, dates de début et de fin de comptage, participants facultatifs, stock théorique conservé au comptage de chaque article, articles non comptés identifiés, circuit simple Contrôleur → Validateur |
| § 3.12 | **Nouveau :** mécanismes de la version 1 supprimés, et pourquoi |
| § 4 | Dépendances et effets transversaux mis à jour |
| § 5 | Structures de données simplifiées (2 tables + journal, au lieu de 4) |
| **§ 6** | **Deux rôles distincts et cumulables : `ControleurStock` et `ValidateurInventaire`** |
| § 7, § 8 | Risques et tests du module ajustés |
| § 9 | Sous-lots D-01 réduits (4 au lieu de 5) et prérequis mis à jour |
| § 10 | Arbitrages tranchés par la version 2 marqués ; ambiguïtés restantes ajoutées (B-01 à B-07) |

Les sections 1 et 2 (hors renvois), ainsi que les arbitrages relatifs aux lots H, D-02, I, J, K et L, sont **inchangés**.

---

## 1. Rappel des problèmes identifiés

| ID | Problème | Constat vérifié |
|---|---|---|
| **C-01** | La fenêtre « Paramétrage » réécrit librement `stock_disponible` (valeur négative comprise) et le stock initial après des mouvements, sans mouvement ni trace | Stock opérationnel 15 contre stock des états 55 |
| **C-02** | Pas d'inventaire ni de régularisation : `AJUSTEMENT` existe dans la table, mais sans sens et ignoré par la valorisation | — |
| **C-03** | Dates de mouvement libres (futures, antérieures à la commande) ; le CMUP étant recalculé par date, l'historique change | CMUP d'une sortie passée de 100 à 200 |
| **E-01** | Mise au rebut sans transaction ni verrou | Lecture du code |
| **E-02** | Commande validée ni soldable ni annulable | — |
| **E-03** | Suppression physique des services et départements (erreur technique, cascade) | Essais |
| **E-04** | Titulaire unique d'un rôle de décision : blocage silencieux | — |
| **E-05, M-01, M-03 à M-06, F-01, F-04** | Cas limites, traçabilité, notifications | Voir l'audit |

**Cause racine commune aux problèmes de stock :** le stock existe sous **deux formes indépendantes**, sans règle qui les relie :
- `articles.stock_disponible`, le stock opérationnel ;
- le stock recalculé (stock initial + mouvements), utilisé par les états et le CMUP.

Chaque opération met à jour les deux à sa façon, et une voie (le paramétrage) ne modifie que la première. **Il faut une architecture où une seule source fait foi et où toutes les opérations passent par un seul point d'entrée.**

**Règle validée conservée :** une demande dont toutes les quantités accordées sont nulles est **considérée comme livrée, sans mouvement de stock** [V]. La recommandation M-02 de l'audit est retirée.

---

## 2. Architecture cible : le registre central du stock (conservée)

### 2.1 Une source de vérité, une projection, un point d'entrée

| Élément | Rôle | Statut |
|---|---|---|
| **Registre des mouvements** (`mouvement_stocks`) + **position d'ouverture** (stock initial et son coût figé) | **Source de vérité** de la quantité et de la valeur ; états, CMUP et stock à un instant s'en déduisent | [V] (version 2, § 5 de vos décisions) |
| **`articles.stock_disponible`** | **Projection** du registre, écrite **uniquement** par le service central, dans la même transaction que le mouvement | [T] |
| **Service `RegistreStock`** | **Seul point d'entrée** de toute opération qui change le stock : réception, livraison, rebut, régularisation du stock initial, **régularisation d'inventaire**. Une transaction unique couvre la chronologie, les quantités, la concurrence, le mouvement, la projection et le journal. | [T] |
| **Garde des modèles** | `Article` refuse toute écriture de `stock_disponible` (et du stock initial après le premier mouvement) hors registre ; `MouvementStock` refuse une date future et toute modification ou suppression | [V] (pas de contournement depuis la fiche article) + [T] |
| **Invariant** | `stock_disponible = ouverture + entrées + ajustements(+) − sorties − rebuts − ajustements(−)` pour tout article, vérifié par le diagnostic et les tests | [T] |

**A-01 : forme de la source de vérité.** Recommandation : (a) registre + projection gardée. Options écartées : (b) registre seul, sans colonne ; (c) conversion du stock initial en mouvement d'ouverture, qui écrirait des données.

### 2.2 Effet sur chaque mécanisme existant

| Mécanisme | Cible | Statut |
|---|---|---|
| **Stock initial** | Modifiable seulement avant le premier mouvement (la projection le suit) ; **verrouillé après** ; correction ensuite par inventaire uniquement ; la régularisation tracée des stocks initiaux négatifs est conservée et passe par le registre | [V] |
| **Paramétrage (C-01)** | `stock_disponible` en lecture seule, refusé côté serveur ; prix et seuil de sécurité toujours modifiables | [V] |
| **Réception de commande** | Inchangée sur le fond (transaction, anti-rejeu, reste à recevoir), par le registre ; **Gestionnaire seul** | [V] |
| **Livraison de demande** | **Intégrale**, aucune livraison partielle automatique ; quantités nulles = livrée sans mouvement ; quantités accordées jamais réinitialisées après un rejet ; par le registre | [V] |
| **Mise au rebut (E-01)** | Transaction, verrou, décrément conditionnel, date du jour, motif obligatoire, par le registre | [T] ; date [V] |
| **Régularisation d'inventaire** | Mouvements `AJUSTEMENT` signés, liés à l'inventaire et à l'article, générés **uniquement** à la validation (§ 3) | [V] |
| **Anciens `AJUSTEMENT` sans sens** | Conservés, toujours ignorés et signalés, jamais réinterprétés | [T] |
| **CMUP (`Valorisation`)** | Règles inchangées ; ajout du traitement des ajustements signés (§ 3.8) et de la **quantité** à un instant | [V] règles CMUP ; [T] extension |
| **États** | Ajustements d'inventaire présentés distinctement (A-09) ; équation de stock exacte | [T] + [A] |

### 2.3 Chronologie (D-02) intégrée au registre

**Règles validées [V] :**
- aucune date future ;
- aucune date antérieure au dernier mouvement de l'article ;
- réception postérieure ou égale à la date de la commande ;
- rebut non antidaté ;
- date du jour autorisée ;
- même date que le dernier mouvement autorisée, avec un ordre déterministe ;
- aucune redatation libre.

**Mise en œuvre [T]**
1. **Plancher** d'un article = le plus grand de ces éléments :
   - la date du dernier mouvement (à défaut, la création de l'article) ;
   - pour une réception, la date de la commande ;
   - **l'instant du dernier comptage de cet article dans un inventaire non encore validé**. Sans ce dernier point, une réception antidatée saisie après le comptage fausserait l'écart.
2. **Bornes par opération :** livraison, rebut et régularisation d'inventaire à la date du jour ; réception entre le plancher et aujourd'hui.
3. **Contrôle** dans la transaction, sous le verrou des articles.
4. **Ordre déterministe :** tri par date puis par numéro d'enregistrement ; index (article, date, numéro).
5. **Date de commande** jamais future (A-17).
6. **Aucune redatation :** une erreur se corrige par une régularisation tracée (inventaire validé).
7. **Les états des périodes passées ne changent plus.**

**Anciennes anomalies (jamais corrigées automatiquement) :**
- **mouvements futurs** : plancher limité à aujourd'hui, et signalement (A-15) ;
- **mouvements hors ordre** : signalés, historique conservé ;
- **réceptions antérieures à leur commande** : signalées ;
- **commandes datées dans le futur** : réception possible à partir de leur date (A-17) ;
- **écarts projection / registre** : signalés, puis résorbés par l'inventaire de reprise (§ 3.10).

---

## 3. Module Inventaire physique (D-01), conception simplifiée

### 3.1 Objets

| Objet | Contenu | Statut |
|---|---|---|
| **Inventaire** | Référence `INV-AAAA-NNNN` ; **type : général ou partiel** ; **date de début de comptage** ; **date de fin de comptage** ; libellé ou observation (facultatif) ; **participants au comptage (texte libre, facultatif)** ; statut ; créateur ; soumission, validation ou rejet (auteur et date) ; indicateur de verrouillage | [V] |
| **Ligne** (une par article) | Article ; **stock théorique conservé à l'instant du comptage** ; **stock physique constaté** ; **écart** et son **sens** (positif, négatif, nul) ; instant et auteur de la saisie ; **motif de l'écart** ; statut **compté** ou **non compté** ; projection à l'instant du comptage et écart de projection (reprise, § 3.10) ; lien vers le mouvement généré | [V] + [T] |
| **Journal de l'inventaire** | En ajout seul : création, ajout ou retrait d'articles (partiel), **chaque saisie ou correction de quantité (avant et après)**, motifs, soumission, rejet (motif), nouvelle soumission, validation | [V] (traçabilité) |

Les participants sont une simple information, en texte libre. **Aucune désignation préalable de compteurs, aucune affectation d'articles, aucun compte requis** [V].

### 3.2 Inventaire général ou partiel

- **Général :** tous les articles concernés, figés à la création. Ce sont les articles actifs du catalogue, plus les articles archivés qui ont encore du stock (B-03).
- **Partiel :** les articles **sélectionnés** par le ControleurStock (sélection libre, avec filtres par catégorie et par type pour aider à la saisie). La liste reste modifiable tant que l'inventaire n'est pas soumis.
- **Un article ne peut figurer que dans un seul inventaire non validé** [T]. Sans cette règle, deux régularisations porteraient sur le même écart.

### 3.3 Dates de début et de fin de comptage

- Date de début ≤ date de fin [T].
- La saisie d'un stock physique n'est acceptée **qu'entre la date de début et la date de fin** (incluses), et jamais dans le futur [T].
- La validation peut intervenir après la date de fin.
- Une prolongation de la date de fin est possible avant la soumission, et journalisée (B-02).

### 3.4 Stock théorique, stock physique, écart

1. **À chaque saisie du stock physique d'un article**, GESTOK conserve le stock **théorique du registre à cet instant précis**, puis calcule l'écart = physique − théorique et son sens. Le stock théorique n'est **pas** celui de la date de début ou de fin [V].
2. **Correction d'une quantité** (avant la soumission, ou après un rejet) : la nouvelle saisie remplace la valeur courante, avec un nouvel instant et un nouveau théorique ; l'ancienne valeur reste dans le journal [V].
3. **Les opérations continuent** pendant l'inventaire : il n'y a **pas de gel** (§ 3.12). Un mouvement postérieur à la saisie est un flux réel : il ne modifie pas l'écart déjà conservé. Le plancher chronologique (§ 2.3) empêche un mouvement daté avant la saisie de fausser l'écart [T].
4. **Signalement à l'examen :** article ayant bougé depuis sa saisie ; **reliquat de commande en cours** sur l'article. Un écart positif peut révéler une réception non saisie, à enregistrer alors comme réception plutôt que comme régularisation [T].
5. **Instant du comptage** = instant de la saisie (B-01).

### 3.5 Articles non comptés

- Toute ligne sans stock physique saisi est **« non comptée »**, affichée distinctement dans la saisie, l'examen et l'état d'inventaire [V].
- Une ligne non comptée **n'est jamais assimilée à un stock nul** et **ne produit aucune régularisation** [V].
- La soumission avec des articles non comptés est **autorisée**, mais ils sont listés et dénombrés pour le validateur, qui peut rejeter l'inventaire pour ce motif (B-04).

### 3.6 Écarts nuls, positifs et négatifs

| Écart | Traitement à la validation | Statut |
|---|---|---|
| **Nul** | Aucun mouvement ; ligne « conforme », conservée comme preuve | [V] |
| **Positif** | Mouvement `AJUSTEMENT` **+écart**, valorisé au **CMUP en vigueur** (le CMUP ne change pas) ; **motif obligatoire** | [V] |
| **Négatif** | Mouvement `AJUSTEMENT` **−écart**, valorisé au CMUP en vigueur (le CMUP ne change pas) ; motif obligatoire. **Refus de valider si le stock courant moins l'écart devient négatif** : un mouvement postérieur est incohérent avec le comptage, l'inventaire est rejeté pour recomptage. | [V] + [T] |
| **CMUP indéterminé** | La quantité est régularisée, mais la valeur reste **« non déterminable »**. **Aucun coût n'est saisi ni inventé**, et le CMUP reste indéterminé jusqu'au retour du stock à zéro, selon la règle existante. | [V] (jamais de coût inventé) |

### 3.7 Régularisation

- **Type `AJUSTEMENT`**, avec :
  - **sens** explicite (+ ou −) ;
  - `source_type = INVENTAIRE` ;
  - lien vers l'**inventaire** (référence) et vers **sa ligne** (unique) ;
  - l'**article** ;
  - le **CMUP utilisé** (vide si indéterminé) ;
  - le motif de la ligne ;
  - l'auteur : le validateur [V].
- **Date :** celle du jour de la validation, jamais la date du comptage. Aucune période passée n'est recalculée [V] (D-02).
- **Aucun stock n'est modifié avant la validation** [V].

### 3.8 Effets sur le CMUP, les rapports et l'historique

- Les ajustements au CMUP en vigueur ne changent pas le CMUP ; la valeur du stock varie de écart × CMUP [V].
- **Équation exacte au franc :** début + entrées + ajustements(+) − sorties − rebuts − ajustements(−) = fin [T].
- **États :**
  - ajustements présentés distinctement (A-09) ;
  - **état d'inventaire** (PDF et Excel) : lignes, théorique, physique, écart, sens, motifs, valeurs, articles non comptés, participants, auteurs [T].
- **Historique :** les périodes passées sont inchangées ; la validation marque un point de reprise daté par article [T].

### 3.9 Validation transactionnelle, concurrence, doubles opérations

**Validation, dans une seule transaction :**
1. Verrou de l'inventaire : statut **Soumis**, non verrouillé.
2. Contrôle de non-auto-validation (§ 4.2).
3. Verrous des lignes, puis des **articles par identifiant croissant**, ordre commun au registre.
4. Pour chaque ligne comptée à écart non nul :
   - chronologie (date du jour supérieure ou égale au plancher) ;
   - stock courant + écart ≥ 0 ;
   - aucun mouvement déjà lié à la ligne ;
   - puis mouvement créé par le registre et **projection mise à jour de façon conditionnelle**.
5. Réalignement explicite de la projection (reprise, § 3.10).
6. Statut **Validé**, verrouillage, journal.

**Tout ou rien :** une ligne en échec annule l'ensemble, avec un message par ligne (A-10, confirmé par « transaction atomique ») [V].

**Protection contre les doubles opérations :**
- une seconde validation échoue sur le statut **et** sur l'unicité ligne → mouvement ;
- livraisons, réceptions et rebuts sur ces articles attendent le verrou ;
- deux saisies simultanées sur une même ligne : verrou de la ligne, la dernière est retenue, les deux restent journalisées.

### 3.10 Écart hérité (reprise)

| Écart | Définition | Effet à la validation |
|---|---|---|
| **Écart physique** | physique − stock du registre à l'instant du comptage | Mouvement de régularisation |
| **Écart de projection** | projection − registre (hérité de C-01) | Réalignement **explicite** de la projection, sans mouvement (le registre fait foi), visible du validateur et journalisé |

Recommandation (A-12) : un **inventaire général de reprise** avant la mise en production, après le diagnostic en lecture seule. **Rien n'est corrigé en dehors d'un inventaire validé** [V].

### 3.11 Circuit de validation

| Étape | Statut | Acteur | Règles serveur |
|---|---|---|---|
| 1. Création (type, dates, libellé, participants, articles si partiel) | **En cours** | ControleurStock | — |
| 2. Saisie des quantités physiques (et corrections) | En cours | ControleurStock | Dans les dates de comptage ; théorique conservé ; journal |
| 3. Calcul des écarts | En cours | GESTOK | Automatique à chaque saisie |
| 4. Soumission | **Soumis** | ControleurStock | Motif présent pour chaque écart ≠ 0 ; non comptés listés |
| 5. Examen | Soumis | ValidateurInventaire | **Lecture seule** : aucune modification des quantités possible |
| 6a. Rejet | → **Rejeté** (modifiable) | ValidateurInventaire | **Motif obligatoire** ; le contrôleur corrige puis soumet à nouveau |
| 6b. Validation | **Validé** (verrouillé) | ValidateurInventaire | § 3.9 ; **pas sur son propre inventaire** ; une seule fois |
| (avant validation) Abandon | **Abandonné** | ControleurStock | Motif ; aucun mouvement ; libère les articles (B-05) |

**Un seul niveau de validation** [V]. Après rejet, l'inventaire redevient modifiable par le ControleurStock, avec l'historique conservé [V].

### 3.12 Mécanismes de la version 1 supprimés

| Mécanisme (version 1) | Décision | Pourquoi |
|---|---|---|
| Campagnes à plusieurs statuts (brouillon, en comptage, en examen, soumise) | **Supprimé** : En cours → Soumis → Validé ou Rejeté | Non indispensable ; la soumission suffit à figer |
| Désignation préalable de compteurs, permission `compter-inventaires` | **Supprimé** | Participants en texte libre, facultatifs |
| Affectation individuelle des articles | **Supprimé** | Non demandé |
| Table d'historique des comptages | **Remplacée** par le journal de l'inventaire (avant et après) | Même traçabilité, structure plus simple |
| Double comptage, ancienneté maximale d'un comptage | **Supprimé** | Non indispensable |
| Remplacement des compteurs | **Supprimé** | Sans objet |
| Validation à plusieurs niveaux, seuils | **Supprimé** : un seul validateur | Non demandé |
| Gel des articles pendant le comptage | **Supprimé** | Le théorique conservé à la saisie et le plancher chronologique suffisent |
| Exclusion motivée des articles non comptés | **Remplacée** par l'identification « non compté » | Plus simple ; jamais considéré comme nul |
| Saisie d'un coût justifié si le CMUP est inconnu | **Supprimé** | Valeur « non déterminable », sans coût inventé |
| **Conservés** (fiabilité) | Théorique à l'instant de la saisie ; un seul inventaire non validé par article ; plancher chronologique ; refus d'un stock négatif ; validation atomique tout ou rien ; unicité ligne → mouvement ; journal ; non-auto-validation | Indispensables à la cohérence du stock |

---

## 4. Rôles, permissions et dépendances

### 4.1 Rôles et permissions

| Rôle (nouveau, cumulable) | Permission | Droits |
|---|---|---|
| **`ControleurStock`** | `gerer-inventaires` | Créer un inventaire, sélectionner les articles (partiel), saisir et corriger les quantités, motiver les écarts, soumettre, soumettre à nouveau après un rejet, abandonner ; consulter ses inventaires |
| **`ValidateurInventaire`** | `valider-inventaires` | Consulter et examiner les inventaires soumis, **valider** ou **rejeter** (motif) ; **aucune** saisie de quantité |

**Mécanisme [T] :** deux capacités **`role_et_permission`**, identiques dans leur principe à `valider-commandes`. Elles exigent le **rôle détenu explicitement**. Le **SuperAdmin**, qui reçoit toutes les permissions, **n'y accède donc pas automatiquement** : il lui faut se voir attribuer le rôle, comme à tout autre utilisateur [V] (« pas d'accès automatique »).

**Cumul [V] :**
- Les rôles s'ajoutent aux rôles existants (cases à cocher préremplies dans la fiche utilisateur, déjà en place) : Gestionnaire + ControleurStock, Demandeur + ControleurStock, Admin + ValidateurInventaire, ValidateurDemande + ValidateurInventaire…
- L'attribution **ne retire jamais** les autres rôles.
- Un test le vérifiera explicitement.

**Attribution maîtrisée [V] :** les rôles sont attribués uniquement par les personnes déjà habilitées à gérer les rôles (`UserPolicy::attribuerRoles` : Admin et SuperAdmin), et chaque attribution est journalisée (`historique_roles`, existant). Il n'y a ni rôle par défaut, ni auto-attribution.

**Consultation :**
- `ControleurStock` et `ValidateurInventaire` voient tous les inventaires ;
- **Gestionnaire** et **Consultant** : inventaires validés et état d'inventaire, en lecture seule (A-14, à confirmer).

### 4.2 Non-auto-validation

Un utilisateur ne peut pas valider « son propre inventaire » [V], c'est-à-dire un inventaire qu'il a **créé**, ou dont il a **saisi ou corrigé au moins une quantité**, ou qu'il a **soumis** (contrôle serveur sur le journal). Un utilisateur qui cumule `ControleurStock` et `ValidateurInventaire` peut donc valider les inventaires des autres, jamais les siens (B-06).

### 4.3 Dépendances entre chantiers

```
H1 Diagnostic (lecture seule) ────────────────────────────────┐ (données réelles pour arbitrer)
H2 Registre + C-01 + E-01 ──► H3 D-02 ──► H4 Valorisation et états des ajustements
                                                   │
                                                   ▼
                      D-01 Inventaire (a → d)  ──►  Inventaire général de reprise (exploitation)
I Clôture des commandes ◄── H2, H3 ; informe D-01 (reliquats)
J Archivage des entités organisationnelles (indépendant)
K Continuité ◄── D-01a (nouveaux rôles), J
L Traçabilité et notifications ◄── I, J, K, D-01
```

- **H2 avant tout :** le point d'entrée unique est indispensable à l'inventaire (régularisation par le registre, invariant).
- **H3 avant D-01 :** le plancher chronologique protège les écarts conservés.
- **H4 avant D-01 :** les ajustements doivent être valorisés et présentés dans les états.
- **I** est indépendant de l'inventaire et peut être avancé ; il fournit les reliquats affichés à l'examen.
- **K** surveillera les nouveaux rôles : au moins un `ValidateurInventaire` actif qui ne soit pas l'auteur.

**Effets transversaux de l'inventaire :**

| Domaine | Effet | Statut |
|---|---|---|
| Commandes et reliquats | Reliquat affiché à l'examen ; une réception non saisie se traite par une réception, jamais par une régularisation ; une commande soldée n'accepte plus de réception | [T] / [A] A-19 |
| Archivage des articles | Interdit pour un article présent dans un inventaire non validé ; un article archivé avec du stock est inclus dans l'inventaire général | [T] / B-03, A-27 |
| Services et départements | Sans effet sur le stock | — |
| Permissions et circuits | Deux nouveaux rôles ; alerte de continuité (K) | [V] / A-25 |
| Journaux | Journal de l'inventaire ; vue d'audit unifiée (L) | [V] / A-29 |
| Notifications | Inventaire soumis → validateurs ; rejeté ou validé → créateur | A-30 |
| Tableaux de bord et rapports | ControleurStock : inventaires en cours ; ValidateurInventaire : inventaires à examiner ; états : ajustements, état d'inventaire ; diagnostic : écart registre / projection | [T] |

---

## 5. Migrations et structures de données envisagées

Toutes ces migrations seront **additives**, **créées mais non exécutées**, et appliquées par l'exploitant après sauvegarde. Aucune n'écrit ni ne corrige de données métier.

| Lot | Migration | Contenu |
|---|---|---|
| H2 | `mouvement_stocks` | `sens` (+ ou −, NULL hors ajustements), `inventaire_ligne_id` (NULL, **unique**), index `(article_id, date_mouvement, id)` |
| D-01a | `inventaires` | Référence, type (général ou partiel), `date_debut_comptage`, `date_fin_comptage`, libellé ou observation, participants (texte), statut, créateur, soumis par et le, validé par et le |
| D-01a | `inventaire_lignes` | `inventaire_id`, `article_id` (**unique ensemble**), `stock_theorique` (au comptage), `stock_physique` (NULL = non compté), `ecart`, `compte_le`, `compte_par`, `motif_ecart`, `projection_au_comptage`, `mouvement_id` (unique) |
| D-01a | `historique_inventaires` | Journal en ajout seul (action, avant et après, motif, auteur, date) |
| D-01a | Rôles et permissions | `ControleurStock`, `ValidateurInventaire`, `gerer-inventaires`, `valider-inventaires` : migration idempotente sur le précédent `creer_role_consultant` (A-23), plus mise à jour du seeder. **Aucun rôle attribué automatiquement.** |
| I | Aucune, ou date de clôture | Statuts « Soldée » et « Annulée » ; actions du journal des commandes |
| J | Clés étrangères | Cascades agences → départements → services remplacées par une restriction (A-22) |
| L | `historique_referentiels`, `notifications` | Journal des référentiels ; notifications internes |

---

## 6. Permissions et responsabilités : synthèse

| Responsabilité | Rôle | Statut |
|---|---|---|
| Créer, renseigner, soumettre un inventaire | **ControleurStock** | [V] |
| Examiner, valider, rejeter | **ValidateurInventaire** | [V] |
| Modifier les quantités pendant l'examen | **Personne** (le validateur ne modifie jamais) | [V] |
| Valider son propre inventaire | **Interdit** (§ 4.2) | [V] |
| Attribuer les rôles | Admin, SuperAdmin (existant), journalisé | [V] |
| Accès automatique du SuperAdmin | **Non** : le rôle explicite est requis | [V] |
| Réceptionner les commandes | **Gestionnaire seul** (inchangé) | [V] |
| Consultant | Lecture seule ; inventaires validés (A-14) | [V] / [A] |

---

## 7. Risques

| Risque | Mesure |
|---|---|
| Régression des livraisons et réceptions en les faisant passer par le registre | Refactorisation à comportement constant ; tests de référence (mouvements, projection, CMUP identiques) ; suite complète |
| Blocage par d'anciens mouvements futurs ou des commandes futures | Plancher limité à aujourd'hui (A-15) ; diagnostic préalable |
| Interblocages | Ordre unique des verrous ; une transaction par opération |
| Écarts hérités importants révélés par la reprise | Diagnostic en lecture seule préalable ; inventaire de reprise validé ; aucune correction automatique |
| Aucun `ValidateurInventaire` distinct de l'auteur | L'inventaire reste soumis sans pouvoir être validé ; alerte K (A-25) |
| Saisie différée (comptage sur papier, saisi plus tard) : théorique pris à la saisie | B-01 : saisir au fil du comptage ; signalement si l'article a bougé |
| Articles non comptés oubliés | Liste et nombre visibles à la soumission et à l'examen ; rejet possible |
| Volume d'un inventaire général | Théorique calculé à chaque saisie ; mesure dans le lot D-01c |
| Migrations non appliquées | `gestok:verifier-prerequis` ; procédure de mise à jour |

---

## 8. Scénarios de tests nécessaires

**Transversal :** assertion d'invariant réutilisable (projection = registre) après chaque scénario ; suite complète (référence 987 réussis sur 989, plus les nouveaux tests).

| Lot | Unitaires | Fonctionnels | Sécurité | Concurrence et atomicité | Non-régression |
|---|---|---|---|---|---|
| H1 | Écarts et anomalies | Jeu d'anomalies connu restitué | — | — | **Aucune écriture** |
| H2 | Garde des modèles | Paramétrage sans écriture du stock ; stock initial avant et après le premier mouvement ; rebut | Requêtes construites | Rebut et livraison sur un état périmé ; erreur injectée → retour arrière | Tests de référence livraison et réception ; quantités accordées conservées ; livraison intégrale ; quantités nulles = livrée sans mouvement |
| H3 | Plancher (veille, jour, lendemain, égalité, ancien mouvement futur, comptage ouvert) | Réception future ou antérieure à la commande refusée ; rebut au jour ; commande future refusée | Date construite | Réception et livraison le même jour | Scénario CMUP 100 → 200 impossible ; états d'une période passée identiques |
| H4 | Ajustements + et − ; CMUP inchangé ; indéterminé | États PDF et Excel identiques avec ajustements | — | — | États sans ajustement identiques |
| D-01 | Théorique à l'instant de saisie ; écarts nuls, positifs, négatifs ; non compté ≠ 0 | Inventaire général et partiel ; dates (saisie hors période refusée) ; participants facultatifs ; correction (journal avant/après) ; soumission ; rejet motivé puis correction et nouvelle soumission ; validation et mouvements liés ; CMUP indéterminé (aucun coût) ; reliquat signalé ; état d'inventaire ; reprise (deux écarts) | **Cumul des rôles sans perte** ; SuperAdmin sans le rôle refusé ; **validateur auteur ou contributeur refusé** ; **validateur ne peut pas modifier une quantité** ; rejet sans motif refusé ; requêtes directes à chaque étape ; Consultant en lecture seule | **Double validation simultanée** : un seul jeu de mouvements ; validation contre livraison ; écart négatif rendu impossible → refus et retour arrière complet ; saisies simultanées | Aucun stock modifié avant la validation ; opérations courantes pendant un inventaire ; états historiques inchangés |
| I à L | (inchangés, voir version 1) | | | | |

---

## 9. Feuille de route réordonnée

| Ordre | Lot | Contenu | Prérequis | Critères de validation |
|---|---|---|---|---|
| 1 | **H1 : diagnostic** | `gestok:stock:diagnostic-coherence` (CSV) et requêtes SQL équivalentes | — | Exhaustif ; **aucune écriture** ; exécuté par vous en lecture seule |
| 2 | **H2 : registre** | `RegistreStock` ; garde des modèles ; C-01 ; E-01 ; livraison, réception et régularisation du stock initial par le registre ; colonnes de mouvement | H1 ; A-01 | Aucune voie de modification hors registre ; invariant ; tests de référence |
| 3 | **H3 : chronologie (D-02)** | Plancher (y compris le comptage non validé), bornes, date de commande, index | H2 ; A-15 à A-17 | Aucun mouvement futur ni sous le plancher ; états passés reproductibles |
| 4 | **H4 : valorisation et états** | Ajustements signés ; quantité à un instant ; présentation dans les 10 états | H2 ; A-09 | Équation au franc ; états sans ajustement identiques |
| 5 | **D-01a : données et rôles** | Tables, rôles `ControleurStock` et `ValidateurInventaire`, capacités, politique, non-auto-validation | H2 à H4 ; A-23 | Matrice d'accès ; cumul des rôles testé |
| 6 | **D-01b : saisie** | Création (général ou partiel, dates, libellé, participants), sélection des articles, saisie et correction, théorique à la saisie, non comptés, journal | D-01a ; B-01 à B-04 | Théorique conservé par article ; non comptés jamais à zéro |
| 7 | **D-01c : circuit et régularisation** | Soumission, examen en lecture seule, rejet motivé, nouvelle soumission, **validation transactionnelle**, mouvements liés, abandon | D-01b ; B-05, B-06 | Aucun stock modifié avant la validation ; double validation impossible ; tout ou rien |
| 8 | **D-01d : rapports et reprise** | État d'inventaire PDF et Excel ; tableaux de bord ; procédure documentée de l'**inventaire général de reprise** (réalisé par l'exploitation, sur décision) | D-01c ; A-12, A-13 ; résultats de H1 | Projection = registre = physique pour les articles repris |
| 9 | **I : clôture des commandes** | Solder, annuler, statuts, journal, onglet, indicateurs | H2, H3 ; A-18 à A-21 | Toute commande validée peut être close ; *avançable avant D-01* |
| 10 | **J : entités organisationnelles** | Archivage des services et départements, refus motivés, réactivation, clés étrangères | A-22 | Plus de suppression physique ; *avançable à tout moment* |
| 11 | **K : continuité** | Alertes (rôles à titulaire unique, dossiers bloqués, **aucun ValidateurInventaire distinct**), garde du dernier titulaire | D-01a, J ; A-24 à A-26 | Aucun blocage silencieux |
| 12 | **L : traçabilité et notifications** | E-05 ; N01 tracée ; archivages motivés ; M-04 ; journal des référentiels ; vue d'audit ; notifications ; F-01 ; F-04 | I, J, K, D-01 ; A-27 à A-32 | Opérations sensibles tracées ; notifications limitées au périmètre |

Chaque lot suit la méthode habituelle : implémentation, tests ciblés, suite complète, rapport, puis commit **uniquement sur votre autorisation**.

---

## 10. Arbitrages

### 10.1 Tranchés par la version 2

| # (version 1) | Objet | Décision |
|---|---|---|
| A-02 | Validateur d'inventaire | **`ValidateurInventaire`**, rôle dédié et cumulable ; le SuperAdmin n'y accède pas sans le rôle |
| A-03 | Qui renseigne | **`ControleurStock`** ; participants en texte libre ; aucune désignation de compteurs |
| A-05 | Gel | **Supprimé** |
| A-06 | Non comptés | **Identifiés, jamais à zéro, sans régularisation** (soumission : voir B-04) |
| A-07 | CMUP inconnu | **Aucun coût saisi** : quantité régularisée, valeur « non déterminable » |
| A-08 | Double comptage, ancienneté | **Supprimés** |
| A-10 | Validation | **Transaction atomique, tout ou rien** ; un seul niveau |
| A-11 | Seuils de double validation | **Supprimés** |

### 10.2 Ambiguïtés nouvelles (version 2)

| # | Question | Recommandation |
|---|---|---|
| **B-01** | Instant du comptage d'un article | **Instant de la saisie dans GESTOK.** En cas de comptage sur papier saisi plus tard, le théorique pris à la saisie peut intégrer des mouvements intervenus entre-temps ; le signalement « article ayant bougé » attire l'attention. Alternative : une heure de comptage déclarable, comprise dans les dates de comptage et jamais future, au prix d'une saisie supplémentaire. |
| **B-02** | Dates de comptage | Début ≤ fin ; saisie seulement dans l'intervalle ; prolongation de la date de fin avant la soumission, journalisée ; validation possible après la fin |
| **B-03** | Périmètre de l'inventaire général | Articles actifs, plus articles archivés ayant du stock |
| **B-04** | Soumission avec des articles non comptés | Autorisée ; non comptés listés et dénombrés ; le validateur peut rejeter pour ce motif |
| **B-05** | Abandon d'un inventaire non validé | Possible par le ControleurStock, avec motif, sans mouvement ; libère ses articles |
| **B-06** | Portée de « son propre inventaire » | Créateur, **ou** utilisateur ayant saisi ou corrigé une quantité, **ou** soumetteur |
| **B-07** | Qui peut renseigner un inventaire créé par un autre ControleurStock | Tout ControleurStock (travail à plusieurs sans affectation), chaque saisie étant journalisée avec son auteur |

### 10.3 Arbitrages inchangés (version 1), toujours ouverts

| # | Question | Recommandation |
|---|---|---|
| **A-01** | Source de vérité | Registre + projection gardée |
| **A-04** | Articles archivés avec du stock | Voir B-03 |
| **A-09** | Ajustements dans les états | Colonne ou section dédiée |
| **A-12** | Reprise | Inventaire général de reprise avant la mise en production, après le diagnostic |
| **A-13** | Réalignement de la projection lors de la reprise | Accepté, s'il est explicite, journalisé et validé |
| **A-14** | Consultation | Gestionnaire et Consultant : inventaires validés, en lecture seule |
| **A-15** | Anciens mouvements futurs | Plancher limité à aujourd'hui ; signalement |
| **A-16** | Rebut | Date du jour imposée par le serveur |
| **A-17** | Date de commande | Future interdite ; anciennes commandes futures réceptionnables à partir de leur date |
| **A-18** | Solde ou annulation d'une commande | Le Validateur commande, avec motif |
| **A-19** | Consultant et commandes clôturées | Soldées : visibles ; annulées : non |
| **A-20** | Réouverture, présentation, indicateurs | Pas de réouverture ; onglet « Clôturées » ; montant engagé = reçu + reliquat ouvert |
| **A-21** | Date de clôture | Le journal suffit |
| **A-22** | Entités organisationnelles | Refus motivés ; réactivation par l'Admin ; restriction au lieu des cascades |
| **A-23** | Création des rôles et permissions | Migration idempotente + seeder, sans attribution automatique |
| **A-24** | Garde du dernier titulaire | Oui |
| **A-25** | Continuité des nouveaux rôles | Alerte si aucun ValidateurInventaire actif ; deux recommandés |
| **A-26** | Suppléance pour les rôles de décision | Non, dans ce cycle |
| **A-27** | Archivage d'un article | Refus s'il est engagé (demande, commande, inventaire non validé) ; avertissement s'il reste du stock |
| **A-28** | Journal des référentiels | Prix, seuil, libellés, archivages, réactivations, blocages |
| **A-29** | Journal central | Journaux par domaine + vue d'audit unifiée |
| **A-30** | Notifications | Internes d'abord ; courriel en option ; relances sans clôture automatique |
| **A-31** | Règle N01 | Conserver et tracer |
| **A-32** | Code mort | Supprimer `destroyArticle` ; documenter le statut inatteignable |

**Règles validées préservées sans changement :**
- livraison intégrale ;
- quantités accordées jamais réinitialisées ;
- demande à quantités nulles livrée sans mouvement ;
- Gestionnaire seul à réceptionner ;
- Consultant en lecture seule ;
- CMUP selon la chronologie réelle, sans valeur inventée ;
- stock disponible non modifiable dans le paramétrage ;
- stock initial verrouillé après le premier mouvement ;
- traçabilité des opérations sensibles.

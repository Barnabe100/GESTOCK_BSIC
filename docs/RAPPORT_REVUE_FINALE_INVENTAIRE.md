# GESTOK : revue finale du module Inventaire, avant validation définitive

| | |
|---|---|
| **Date** | 15-12-2026 |
| **Branche** | `feature/etats-stock-cmup` (base `999ff68`), module non commité |
| **Nature** | Audit, sans modification du code. Les corrections sont **proposées** et attendent votre autorisation |
| **Suite donnée** | 16-12-2026 : C-A à C-D autorisées ; DM-1 à DM-4 et I-07 tranchés. Réalisation : `docs/RAPPORT_CORRECTIONS_FINALES_INVENTAIRE.md` |
| **Références** | `docs/RAPPORT_IMPLEMENTATION_INVENTAIRE.md`, `docs/INVENTAIRE_GUIDE_FONCTIONNEL_ET_TECHNIQUE.md`, `docs/RAPPORT_H1_DIAGNOSTIC_STOCK.md` |

**Méthode.** J'ai relu le code du module et des mécanismes modifiés. J'ai aussi exécuté un test de constat **hors du dépôt**, sur la base de test isolée `gestok_test` ; le fichier est conservé dans `/tmp/claude-0/s/990126568979/scratchpad/revue/ConstatsRevueTest.php`. Aucune donnée réelle n'a été lue ni modifiée ; aucun fichier de code n'a été modifié ; seul ce rapport a été créé.

---

## 0. Synthèse

| Point | État actuel | Risque | Recommandation | Correction nécessaire |
|---|---|---|---|---|
| **2. Motif d'écart obligatoire** | **Non appliqué.** Motif facultatif, côté serveur comme dans l'interface ; soumission et validation acceptées sans motif (constat P2-a, P2-b). Un motif reste attaché à la ligne après un recomptage qui change l'écart (constat P2-c) | Écarts validés sans justification ; motif inexact après correction | Contrôle serveur à la soumission et à la validation ; champ signalé obligatoire dans l'interface ; motif à ressaisir si l'écart change | **Oui** (C-A), minimale, à autoriser |
| **3. Ajustements distincts dans les états** | Provisoire : surplus dans les entrées, manques dans les sorties, avec une note | Lecture trompeuse : un surplus figure dans l'« état des entrées » avec un « prix » égal au CMUP | Colonnes « Ajustements » dans les états de stock ; ajustements retirés des états des entrées et des sorties ; nouvel état « Ajustements d'inventaire » | **Oui** (C-B), après **décision de présentation** |
| **4. Plusieurs contrôleurs** | **Non permis.** Un second ControleurStock ne voit pas l'inventaire d'un collègue et ne peut pas y saisir (constats P4-a à P4-c : 403) | Écart avec votre attente ; comptage d'un inventaire général par une seule personne | Ouvrir les inventaires non clos à tout ControleurStock, auteur tracé par ligne ; non-auto-validation inchangée | **Oui** (C-C), mais **décision métier** : contredit la règle de périmètre de la demande précédente (§ 14) |
| **5. Réalignement de la projection** | Conforme sur l'essentiel : distinct, explicite, motivé, sans mouvement, tracé | 3 ambiguïtés (§ 5) : demande possible sans écart à corriger ; acceptation globale par le validateur ; résultat attendu peu visible | Refuser la demande quand il n'y a rien à réaligner ; afficher « disponible avant → après » au validateur | Mineure (C-D), à autoriser ; décision sur l'acceptation ligne par ligne |
| **6. Règles existantes modifiées** | Conformes ; tests de non-régression verts | Concurrence vérifiée par analyse, sans test à deux connexions pour le rebut et la validation | Ajouter des tests de concurrence réelle | Non bloquante (amélioration reportable) |
| **7. C-01** | Toujours présent : le paramétrage écrase le stock disponible et le stock initial | Écarts créés hors mouvement | Lot H2 (§ 7) | Hors mission |

**Répartition demandée :**

| Catégorie | Points |
|---|---|
| **Règles déjà respectées** | Écarts physique et disponible/registre calculés et présentés séparément ; régularisation explicite, motivée, sans mouvement, tracée ; non-auto-validation étendue à toute participation ; auteur réel de chaque saisie conservé (`compte_par` + journal) ; journal en ajout seul ; rebut transactionnel ; refus des stocks négatifs ; refus des mouvements antidatés avant le comptage ; ordre de verrouillage cohérent ; équation des états exacte ; anciens ajustements sans sens ignorés |
| **Anomalies techniques** | AT-1 : motif d'écart non exigé (contraire à votre règle). AT-2 : motif conservé après un recomptage qui change l'écart. AT-3 : régularisation « sans effet » journalisée et comptée comme une régularisation (constat P5-a) |
| **Décisions métier nécessaires** | DM-1 : plusieurs contrôleurs (point 4). DM-2 : présentation des ajustements dans les états (point 3). DM-3 : le validateur accepte-t-il les régularisations en bloc ou ligne par ligne ? DM-4 : abandon pendant « À valider » (I-04). DM-5 : fuseau horaire (I-07) |
| **Améliorations reportables** | Tests de concurrence multi-connexions ; état d'inventaire PDF et Excel et indicateurs (I-06) ; ajustements dans le graphique mensuel des tableaux de bord ; lots H2 et H3 (I-05) |

---

## 1. Décisions I-01 à I-07

Ces décisions figurent au § 8 du rapport d'implémentation. Leur contenu se limite à ce qui y est écrit ; rien n'est ajouté.

| # | Question | Comportement actuel | Conséquences | Recommandation | Décision métier ? |
|---|---|---|---|---|---|
| **I-01** | Motif obligatoire pour tout écart non nul à la soumission ? | Facultatif ; le récapitulatif compte les « écarts sans motif » | Validation possible sans explication | **Tranchée par vous** dans la présente demande (oui, surplus comme manque). Mise en œuvre : C-A | Non, déjà prise. Reste à décider du traitement d'un motif après correction (§ 2.3) |
| **I-02** | Présentation des ajustements dans les états (A-09) | Inclus dans les entrées et sorties, avec une note | Voir § 3 | **Tranchée par vous** (présentation distincte). La forme reste à choisir : C-B | **Oui**, sur la forme (§ 3.4) |
| **I-03** | Plusieurs contrôleurs sur un même inventaire (B-07) | Non : périmètre limité au créateur (et à ceux qui ont saisi ou soumis) | Voir § 4 | Ouvrir les inventaires non clos à tout ControleurStock : C-C | **Oui** : contredit la règle de périmètre de la demande précédente |
| **I-04** | Abandon pendant « À valider » | Autorisé au contrôleur (tout inventaire non validé) | Le contrôleur peut retirer un inventaire en cours d'examen. Pas de conflit technique (verrou), mais le validateur perd la main | Le restreindre : abandon possible en Brouillon, En comptage et Rejeté seulement ; en « À valider », le validateur rejette d'abord | **Oui** (simple) |
| **I-05** | Lots H2 (registre central, C-01) et H3 (D-02 complet) | Non réalisés | C-01 reste ouvert (§ 7) ; D-02 partiel (seul le plancher du comptage) | H2 avant la généralisation du module ; l'inventaire général de reprise peut le précéder | Calendrier à fixer |
| **I-06** | État d'inventaire PDF et Excel ; indicateurs | Absents. La fiche à l'écran et l'historique existent | Pas de document imprimable de l'inventaire validé | Lot D-01d | Priorité à fixer |
| **I-07** | Fuseau horaire | `UTC` (`config/app.php`) | La « date du jour » (périodes, plancher, date des ajustements) peut différer de la date locale si le site n'est pas à UTC | Indiquer le fuseau du site avant H3. Si le site est à UTC, rien à faire | **Oui** (information du site) |

---

## 2. Motifs des écarts (votre règle : motif obligatoire pour tout écart non nul)

### 2.1 Constat

| Vérification | Résultat | Preuve |
|---|---|---|
| Validation côté serveur | **Absente.** `GestionInventaires::saisir` accepte un motif vide ; `soumettre` et `valider` ne contrôlent pas les motifs | P2-a : « Inventaire soumis pour validation. » avec un écart de −3 sans motif ; P2-b : validé, motif `NULL` |
| Validation côté interface | **Absente.** Champ facultatif (`comptage.blade.php:95`, sans `required`), signalé seulement par le compteur « écart(s) sans motif » | Lecture du code |
| Contournement par une requête directe | Sans objet tant que la règle n'existe pas côté serveur | — |
| Conservation dans l'historique | **Oui.** Événement `motif_ecart` avec l'ancien et le nouveau motif, l'auteur et l'heure ; le motif figure aussi dans l'événement `ajustement_cree` | Tests `InventaireComptageTest` |
| Traçabilité des corrections successives | **Oui pour les quantités** (`correction_quantite` avec avant et après). **Ambiguïté pour le motif** : il reste attaché à la ligne quand l'écart change | P2-c : motif « Casse de deux unités » conservé alors que l'écart passe de −2 à +3 |

### 2.2 Correction minimale proposée (C-A), non développée

1. **Serveur, soumission** (`GestionInventaires::soumettre`) : refus si une ligne comptée a un écart non nul et un motif vide. Le message liste les articles concernés (`RefusInventaire` avec détails).
2. **Serveur, validation** (`GestionInventaires::valider`) : même contrôle, ajouté aux contrôles bloquants. Il couvre un inventaire déjà soumis avant la règle et toute requête directe.
3. **Recomptage** (`saisir`) : si un nouveau comptage **change la valeur de l'écart**, le motif est effacé, avec un événement `motif_ecart` (ancien motif → vide) dans le journal. Il doit alors être ressaisi : la justification correspond toujours à l'écart présenté.
4. **Interface** : astérisque et bordure d'alerte sur le motif des lignes avec écart ; la fenêtre de soumission liste les lignes sans motif. Le serveur reste la seule garantie.
5. **Longueur minimale** : motif non vide après suppression des espaces. Proposition : 5 caractères au moins, pour écarter « . » ou « x ».
6. **Tests** : refus de soumission (écart positif, écart négatif) ; acceptation d'un écart nul sans motif ; refus de validation d'un inventaire soumis sans motif ; effacement du motif après un recomptage qui change l'écart ; conservation du motif si l'écart est inchangé ; journal.

**Effet sur l'existant :**
- les tests actuels qui valident des écarts sans motif devront fournir un motif ; ce sont des tests du module, pas des tests historiques ;
- les autres fichiers ne changent pas.

**À décider :** effacer le motif quand l'écart change (recommandé), ou le conserver en le signalant ; longueur minimale de 5 caractères.

---

## 3. Ajustements dans les états PDF et Excel

### 3.1 États concernés

| État | Source | Ajustements aujourd'hui |
|---|---|---|
| État des stocks en quantité : PDF `etats/stocks/etat_periode`, Excel `EtatStockExport` | `EtatsStock::quantite()` | Surplus inclus dans les entrées, manques dans les sorties |
| État valorisé : PDF `etat_valorise`, Excel `EtatStockValoriseExport` | `EtatsStock::valorise()` | Idem, en quantité et en valeur |
| État des entrées : PDF `entrees_stock`, Excel `EtatEntreeStockExport` | `EtatsStock::entrees()` | Surplus listés comme des entrées, le « prix » affiché étant le CMUP |
| État des sorties : PDF `sorties_stock`, Excel `EtatSortieStockExport` | `EtatsStock::sorties()` | Manques listés comme des sorties |
| Stock final : PDF `stock_final`, Excel `EtatStockFinalExport` | `EtatsStock::final()` | Quantité correcte (ajustements signés inclus) ; aucune colonne de mouvement |
| États des demandes, articles, commandes | `EtatsDemandes`, etc. | Non concernés (sorties liées à une demande ; pas d'ajustement) |
| Tableau de bord (graphique mensuel) | `Indicateurs::mouvements` | Ajustements ignorés |

### 3.2 Calculs, CMUP, double comptage, anciens mouvements

- **Calculs actuels exacts** : stock de début + entrées − sorties = stock de fin, en quantité et en valeur (testé).
- **CMUP** : la valeur d'un ajustement vient de `Valorisation` (variation de la valeur du stock au CMUP courant, qui ne change pas). Aucune duplication de calcul n'est à prévoir : la présentation distincte n'ajoute qu'un regroupement.
- **Risque de double comptage** : il apparaît si un ajustement figure à la fois dans une colonne « Ajustements » et dans les entrées ou les sorties. La solution proposée les retire des entrées et des sorties dans les mêmes fonctions (`EtatsStock`). Un test d'équation le contrôlera.
- **Anciens mouvements** : les `AJUSTEMENT` sans sens restent ignorés et signalés par la note « Mouvement d'ajustement non pris en compte ». Les états d'une période sans ajustement d'inventaire restent **identiques** (seules des colonnes vides ou à zéro s'ajoutent).

### 3.3 Solution proposée (C-B), non développée

1. **État en quantité** : colonnes « AJUSTEMENTS + (SURPLUS) » et « AJUSTEMENTS − (MANQUES) » entre les sorties et le stock de fin. Équation : début + entrées + surplus − sorties − manques = fin.
2. **État valorisé** : mêmes deux colonnes, en quantité et en valeur. Le PDF passe de 9 à 13 colonnes ; voir l'alternative en § 3.4.
3. **États des entrées et des sorties** : ajustements **retirés**. Ces états redeviennent strictement les réceptions d'une part, les livraisons et rebuts d'autre part, comme avant le module.
4. **Nouvel état « Ajustements d'inventaire »** (PDF et Excel), période et catégorie comme les autres. Par ligne : date, référence de l'inventaire, article, sens, quantité, CMUP appliqué, valeur, motif de l'écart. Totaux par catégorie et total général ; surplus et manques totalisés séparément.
5. **Note de bas d'état** : la mention « inclus dans les entrées et les sorties » est remplacée par un renvoi à la colonne ou à l'état dédié.
6. **Fichiers touchés** (estimation) :
   - `app/Etats/EtatsStock.php`, `app/Etats/Valorisation.php` (libellé de la note) ;
   - les 4 vues et 4 exports des états de stock ;
   - une vue et un export nouveaux ;
   - une route et une entrée du menu des états (`etats/stocks-periode/menu`, fenêtres modales) ;
   - les tests des états (`tests/Feature/Etats/*`, dont la mise en page) et du module.

   Aucun calcul du CMUP n'est modifié.
7. **Tests** :
   - équation exacte avec des ajustements ;
   - états sans ajustement identiques à aujourd'hui ;
   - entrées et sorties sans ajustement ;
   - totaux du nouvel état ;
   - PDF et Excel concordants (en-têtes, colonnes, totaux) ;
   - ancien ajustement sans sens toujours ignoré.

### 3.4 Décision de présentation à prendre (DM-2)

| Option | Quantité | Valorisé | Avantage | Inconvénient |
|---|---|---|---|---|
| **A (recommandée)** | Deux colonnes, + et − | Deux colonnes, + et − (13 colonnes) | Surplus et manques lisibles séparément | PDF valorisé plus dense (police réduite ou paysage) |
| B | Deux colonnes, + et − | Une colonne « Ajustement net » (11 colonnes) | PDF lisible | Surplus et manques confondus dans le valorisé |
| C | Inchangé | Inchangé | Aucun impact | Ne répond pas à votre demande ; seul l'état dédié sépare les ajustements |

---

## 4. Participation de plusieurs contrôleurs

### 4.1 Constat : non permise aujourd'hui

| Vérification | Résultat |
|---|---|
| Un second ControleurStock voit l'inventaire d'un collègue | **Non** (P4-a). La liste ne montre que le périmètre « créé, renseigné, soumis » (`Perimetre::visibles`) |
| Peut ouvrir la fiche | **Non** : 403 (P4-b) |
| Peut saisir ou corriger une quantité | **Non** : 403 (P4-c ; politique `piloter`) |
| Identification de l'auteur réel de chaque saisie | **Déjà en place** : `inventaire_lignes.compte_par` et `compte_le` ; journal (`effectue_par`, `auteur`) pour chaque saisie, correction ou motif |
| Interdiction de valider ou rejeter pour tout participant | **Déjà en place et testée** : `Perimetre::aParticipe` couvre la création, l'ajout ou le retrait d'articles, la saisie, la correction, le motif, la demande de régularisation, la soumission et la reprise ; elle est revérifiée sous verrou dans le service |
| Cohérence des routes et requêtes directes | Oui : toutes les actions passent par la politique ; une requête directe d'un collègue reçoit 403 |

Ce comportement découle de la règle de la demande précédente (§ 14 : « Le contrôleur consulte ses propres inventaires. Un inventaire est considéré comme appartenant à son périmètre s'il l'a créé, y a saisi ou corrigé au moins une quantité, ou l'a soumis »). Votre attente actuelle la contredit : **une décision métier est nécessaire** (DM-1).

### 4.2 Correction proposée (C-C), non développée

1. **Visibilité** : tout ControleurStock voit tous les inventaires **non clos** (Brouillon, En comptage, À valider, Rejeté). Les inventaires clos restent visibles selon le périmètre actuel (créé, renseigné, soumis), plus le périmètre de lecture des validés pour le Gestionnaire et le Consultant.
2. **Actions** : la politique `piloter` est accordée à tout ControleurStock sur un inventaire non clos (saisie, correction, motif, sélection, soumission, reprise). **À décider** : l'abandon reste-t-il réservé au créateur ? Recommandation : non, mais motif obligatoire et journalisé, comme aujourd'hui.
3. **Inchangé** :
   - l'auteur de chaque saisie (déjà enregistré) ;
   - la non-auto-validation (toute participation, même une seule saisie, exclut de la décision) ;
   - les routes.
4. **Interface** : colonne « Compté par » déjà présente ; ajouter dans la liste une colonne « Participants GESTOK », calculée à partir du journal.
5. **Tests** :
   - un collègue voit l'inventaire, saisit et corrige ;
   - l'auteur réel est enregistré dans la ligne et le journal ;
   - un collègue ayant saisi une seule quantité ne peut ni valider ni rejeter, même s'il a aussi le rôle de validateur ;
   - un inventaire clos d'un collègue reste invisible ;
   - un utilisateur non contrôleur reçoit toujours 403.

**Distinction rappelée :** participer donne le droit d'agir sur le comptage ; cela retire le droit de décider.

---

## 5. Réalignement de la projection

| Exigence | Constat |
|---|---|
| Deux écarts calculés et présentés séparément | **Respecté.** « Écart physique » (physique − registre) et « Écart disponible / registre » (projection − registre au comptage) : deux colonnes et deux compteurs distincts dans le récapitulatif ; le contrôle actuel est recalculé à part |
| Demande explicite et motif | **Respecté.** Case à cocher par ligne, motif d'au moins 10 caractères, journal `regularisation_demandee` ou `regularisation_retiree` |
| Décision du validateur tracée | **Respecté globalement.** La validation applique toutes les régularisations demandées, chacune journalisée (`regularisation_projection`, auteur = validateur, avant et après, motif). **Ambiguïté** : le validateur ne peut pas accepter une régularisation et en refuser une autre ; il doit rejeter tout l'inventaire (DM-3) |
| Aucun mouvement physique artificiel | **Respecté.** Aucun mouvement créé (testé) ; seule `articles.stock_disponible` change |
| Ne masque pas un écart physique réel | **Respecté.** L'ajustement physique est calculé sur le registre, indépendamment de la projection. La projection est ensuite alignée sur « registre + écart », c'est-à-dire sur le comptage physique (plus les mouvements ultérieurs) |
| Ne contourne pas les protections | **Respecté**, sous réserve : la cible est toujours le registre après ajustement, jamais une valeur libre. Une projection écrasée entre le comptage et la validation bloque la ligne. La régularisation peut **augmenter** le stock disponible (si la projection était inférieure au registre), ce qui est conforme à son objet puisque la valeur est fondée sur le comptage |
| **AT-3 : régularisation sans objet** | **Anomalie mineure.** La demande est acceptée même si le stock disponible est déjà égal au registre. À la validation, l'opération est journalisée et comptée « 1 régularisation » alors que rien n'a changé (P5-a) |
| Visibilité pour le validateur | **À améliorer.** Le résultat attendu (« disponible X → Y ») n'est affiché que pour les lignes avec un écart physique ; pour une ligne à écart nul avec régularisation, seule la demande et son motif apparaissent |

**Correction minimale proposée (C-D), non développée :**
1. Refuser la demande de régularisation si l'écart disponible/registre au comptage est nul (« rien à réaligner »).
2. À la validation, si l'écart est devenu nul, ne pas compter l'opération comme une régularisation et journaliser « Régularisation sans effet ».
3. Afficher, pour toute ligne avec régularisation demandée, « stock disponible actuel → après validation » sur la page de validation.
4. Ajouter les tests correspondants.

**Décision DM-3 :** acceptation globale (situation actuelle, recommandée pour rester simple) ou acceptation ligne par ligne (ce qui ajoute une décision par ligne et un statut intermédiaire).

---

## 6. Modifications des règles existantes

| Modification | Vérification | Tests | Risque de concurrence |
|---|---|---|---|
| **Rebut** transactionnel et verrouillé | Contrôle sur la projection verrouillée ; décrément conditionnel (`stock_disponible >= q`) ; mouvement dans la même transaction ; messages inchangés (« Stock insuffisant », « Article mis au rebut ») ; 404 pour un article inconnu | `InventaireNonRegressionTest::test_mise_au_rebut_inchangee_et_desormais_atomique`, suite historique verte | Un seul article verrouillé, donc pas d'interblocage possible. Sérialisé avec la livraison, la réception, la saisie et la validation d'inventaire. **Limite inchangée** : le contrôle porte sur la projection, pas sur le registre (H1 AC-07, lot H2) |
| **Stocks négatifs** | Validation d'inventaire : refus si le registre ou la projection deviennent négatifs ; rebut et livraison : décrément conditionnel | `test_refus_si_l_ajustement_rend_le_stock_negatif`, tests L14 | Écritures sous verrou, donc pas de fenêtre de course |
| **Mouvements antidatés avant le comptage** | Réception et rebut refusés si leur date précède le dernier comptage de l'article (inventaire non abandonné) ; la date du comptage reste permise ; contrôle sous verrou, après le verrouillage des articles | `test_aucun_mouvement_antidate_avant_le_comptage` | La saisie d'un comptage verrouille aussi l'article, donc pas de course. **Limite** : une réception **datée dans le futur** reste possible (D-02, lot H3) ; si elle est saisie avant un comptage, elle entre dans le stock théorique (H1 AC-15) |
| **Ordre de verrouillage** | Réception : commande, lignes, puis articles par identifiant croissant. Livraison : demande, lignes, articles croissants. Validation et saisie d'inventaire : inventaire, lignes, articles croissants. Rebut : un article | `test_reception_multi_lignes_avec_verrouillage_ordonne`, tests de concurrence historiques (`LivraisonConcurrenceTest`, `ReceptionCommandeConcurrenceTest`) verts | Les articles sont toujours verrouillés en dernier et par ordre croissant, donc aucun cycle. La réception n'a qu'une tentative (inchangé) |
| **États avec ajustements** | Équation exacte ; états sans ajustement inchangés ; anciens ajustements ignorés | `test_etats_de_stock_incluent_les_ajustements_avec_une_equation_exacte`, `test_ancien_ajustement_sans_sens_toujours_ignore`, tests `Etats/*` verts | Lecture seule |

**Amélioration reportable :** les tests de concurrence du module (double validation, validation contre rebut) utilisent une seule connexion. L'idempotence repose sur le verrou et sur la contrainte unique, toutes deux testées ; un test à deux connexions, comme ceux du lot L14, renforcerait la preuve.

Résultat de la suite complète au dernier lot : 1 048 tests, 1 046 réussis, et les 2 échecs historiques (`AuthenticationTest::test_users_can_logout`, `ExampleTest`).

---

## 7. C-01 : paramétrage qui écrase le stock (non corrigé, documenté)

### 7.1 Écrans, routes, champs

| Écran | Route | Méthode | Champs qui modifient le stock |
|---|---|---|---|
| Liste des articles, fenêtre « Stock » (`resources/views/articles/index.blade.php` : bouton `#stockModal`, formulaire `#formStock`, champs l. 284 et 301) | `PUT /articles/{article}` (`articles.update`), branche active quand `stock_initial` est envoyé | `ArticleController::update`, l. 139-170 | **`stock_disponible`** : écrit tel quel (aucune validation ; négatif accepté ; vide = erreur 500). **`stock_initial`** : modifiable même après des mouvements (seule une valeur négative est refusée). `prix_unitaire` et `stock_securite` : sans effet sur la quantité |
| Création d'un article (`articles/create` ; le champ n'est pas affiché, mais le serveur l'accepte) | `POST /articles` (`articles.store`) | `ArticleController::store`, l. 43-80 | **`stock_disponible`** (`nullable\|integer`, négatif accepté) ; `stock_initial` forcé à 0 |

**Qui :** la capacité `gerer-stock` (rôle Gestionnaire, et SuperAdmin par la permission). Le Consultant et les rôles d'inventaire ne l'ont pas.

### 7.2 Risques

- **Projection** : modifiable librement, sans mouvement ni journal, ce qui crée un écart avec le registre. Les livraisons et rebuts sont alors acceptés ou refusés à tort (H1 AC-01, AC-07, AC-08).
- **Stock initial** : sa modification après des mouvements réécrit rétroactivement les états et le registre (H1 AC-02).
- **Mise à jour perdue** : une fenêtre restée ouverte pendant une livraison écrase le résultat de celle-ci (H1 AC-09).
- **Inventaire** : une modification faite entre le comptage et la validation rend l'instantané obsolète.

### 7.3 Protections actuellement présentes

- Stock initial négatif refusé (formulaire et modèle), avec une régularisation tracée pour les valeurs négatives existantes.
- Coût du stock initial figé au premier mouvement.
- **Module Inventaire** : la validation **bloque** toute ligne dont le stock disponible ou le registre a changé hors mouvement depuis le comptage (contrôles 1 et 2) et demande un nouveau comptage (testé : `test_projection_ecrasee_apres_comptage_bloque_la_validation`, `test_validation_atomique_une_ligne_bloquante_annule_tout`).
- La régularisation de projection permet de **corriger** l'écart créé par C-01, de façon explicite et tracée.

### 7.4 Correction à prévoir (lot H2, sécurisation du registre)

1. Le serveur n'accepte plus `stock_disponible` dans `store` ni dans `update` ; le champ devient en lecture seule dans la fenêtre.
2. Le stock initial est refusé dès qu'un mouvement existe. Avant le premier mouvement, la projection est alignée sur le stock initial dans la même écriture.
3. Garde du modèle `Article` : aucune écriture de `stock_disponible` hors du service central `RegistreStock` ; retrait du `$fillable`.
4. Validation des champs du paramétrage (`prix_unitaire`, `stock_securite`, valeurs vides), qui supprime l'erreur 500.
5. Verrou de l'article pendant le paramétrage.
6. Tests :
   - paramétrage sans écriture du stock ;
   - stock initial avant et après le premier mouvement ;
   - non-régression des quantités accordées, des livraisons et des réceptions.
7. Les écarts existants ne sont **pas** réalignés automatiquement : ils sont résorbés par l'inventaire général de reprise et la régularisation de projection.

---

## 8. Corrections proposées, en attente d'autorisation

| Code | Objet | Nature | Prérequis |
|---|---|---|---|
| **C-A** | Motif obligatoire pour tout écart non nul (serveur à la soumission et à la validation, interface, effacement du motif si l'écart change, tests) | Correction minimale, conforme à votre règle | Choix : effacer le motif si l'écart change (recommandé) ; longueur minimale de 5 caractères |
| **C-B** | Ajustements présentés distinctement dans les états, plus un nouvel état « Ajustements d'inventaire » | Évolution ciblée des états | Décision DM-2 (option A recommandée) |
| **C-C** | Plusieurs contrôleurs sur les inventaires non clos | Évolution des droits | Décision DM-1 (remplace la règle de périmètre précédente) ; abandon réservé ou non au créateur |
| **C-D** | Régularisation sans objet refusée ; affichage « avant → après » | Correction mineure | Décision DM-3 (acceptation globale recommandée) |
| — | Abandon interdit en « À valider » | Ajustement de règle | Décision DM-4 |

Aucune de ces corrections n'a été développée. Je les réaliserai, avec leurs tests et la mise à jour de la documentation, après votre autorisation, correction par correction si vous le souhaitez.

---

## 9. Contraintes respectées pendant cette revue

- Aucun fichier de code, aucune migration, aucune donnée ni configuration modifiés ; seul ce rapport a été créé.
- Aucune migration exécutée sur une base réelle ; aucune régularisation de stock.
- Constats établis par un test placé hors du dépôt, sur la base de test isolée.
- Aucun commit, aucun push, aucun déploiement.

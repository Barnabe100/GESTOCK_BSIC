# Audit fonctionnel global et métier de GESTOK

**Version auditée :** branche `feature/etats-stock-cmup`, commit `999ff68` (lots A à G intégrés).
**Date :** 14-12-2026.
**Nature :** audit, sans aucune modification du code, des vues, des migrations ni des données. Les vérifications dynamiques ont été faites uniquement sur la base de test isolée `gestok_test`, par des tests placés hors du dépôt.

---

## 1. Résumé exécutif

**Le circuit des demandes et des commandes est cohérent et robuste**, ainsi que les validations, les habilitations, la traçabilité des décisions et les règles CMUP. Les lots successifs l'ont nettement consolidé :
- journal en ajout seul et motifs obligatoires ;
- livraison atomique et réception de commande protégée contre le rejeu ;
- coût du stock initial figé ;
- périmètres par rôle et protection du dernier SuperAdmin ;
- 989 tests automatisés.

**En revanche, l'intégrité du stock et de sa valorisation présente des failles importantes**, vérifiées par des essais réels :

1. **Le stock disponible peut être réécrit librement** depuis la fenêtre « Paramétrage » des articles, y compris en valeur négative, sans mouvement, sans motif et sans trace. Le stock initial peut aussi y être changé après des mouvements. Le stock utilisé pour livrer peut alors diverger durablement du stock calculé dans les états (essai : **15 en stock opérationnel contre 55 dans les états** pour le même article).
2. **Aucune procédure d'inventaire ni d'ajustement** n'existe. Les types `INVENTAIRE` et `AJUSTEMENT` sont prévus mais non implémentés, si bien que la seule façon de corriger un écart physique est la réécriture du point 1.
3. **Les dates des mouvements sont libres** (réception de commande, mise au rebut), y compris dans le futur ou avant la date de la commande. Comme le CMUP est recalculé dans l'ordre des dates, une saisie antidatée **modifie rétroactivement le coût des sorties passées** (essai : CMUP d'une sortie déjà valorisée passé de 100 à 200).
4. **La mise au rebut n'est ni transactionnelle ni verrouillée**, contrairement à la livraison et à la réception.
5. **Une commande validée ne peut être ni soldée ni annulée** : si le fournisseur ne livre pas tout, elle reste indéfiniment « Validée » et n'apparaît jamais au Consultant.

S'y ajoutent des points de fiabilité de moindre gravité :
- suppression physique des services et départements, avec une erreur technique ou une cascade silencieuse ;
- blocage d'une demande ou d'une commande d'un titulaire unique d'un rôle de décision ;
- erreur technique à la création d'une demande sans objet ;
- livraison « à vide » d'une demande dont toutes les quantités accordées sont nulles ;
- modifications des référentiels et archivages non tracés.

**Réponse à la question posée :** GESTOK est **fonctionnellement cohérent pour la gestion des demandes, des validations et des commandes**. Il n'est **pas encore suffisamment fiable pour une mise en production comme outil de gestion de stock et de valorisation** tant que les points 1 à 4 ne sont pas corrigés : ils touchent directement l'exactitude du stock et des montants. Un lot correctif ciblé, sans refonte, suffit pour les traiter (§ 10).

---

## 2. Périmètre et méthode

### 2.1 Éléments examinés

| Élément | Volume |
|---|---|
| Routes | 182 |
| Contrôleurs | 36 |
| Modèles | 22 |
| Migrations | 39 |
| Commandes Artisan | 12 |
| Vues | 164 |
| Fichiers de tests | 87 (989 tests, dernière exécution sur ce commit : 987 réussis, 2 échecs historiques sans lien métier) |
| Services métier | `Capacites`, politiques, `JournalDemandes`, `JournalCommandes`, `Valorisation`, `CoutStockInitial`, `RegularisationStockInitial`, `GestionInterims`, `DesignationSuperieur`, `CycleDeVieComptes`, `StructureOrganisationnelle`, tableaux de bord |
| Tâches planifiées | **aucune** (`Console/Kernel::schedule` vide) |

Les exports PDF, Excel et CSV avaient été audités et harmonisés aux lots CMUP, F et G ; ils ont été repris ici sous l'angle de la cohérence avec le stock opérationnel.

### 2.2 Méthode

1. **Reconstitution des processus** à partir du code (contrôleurs, services, politiques, statuts) et des décisions validées des lots précédents, qui servent de référence.
2. **Comparaison** entre la règle métier, le code, ce que l'interface permet réellement, et les cas normaux puis exceptionnels (requêtes directes, concurrence, données anciennes).
3. **Vérification dynamique** des points douteux par un test isolé sur `gestok_test`, hors dépôt, sans altérer de base réelle : 16 constats mesurés, reproduits au § 6.
4. **Pas de conclusion fondée sur la seule existence d'un test.** Un comportement n'est déclaré satisfaisant que si le code le garantit côté serveur.

Chaque résultat est qualifié **anomalie avérée** (comportement incorrect constaté) ou **recommandation** (amélioration ou règle à arbitrer).

---

## 3. Cartographie des modules et circuits

```
Organisation (agences, départements, services) ──┐
Utilisateurs, rôles, supérieurs, remplacements ──┼─► Habilitations (Capacites, politiques, CompteBloque)
                                                  │
DEMANDES : création ─► soumission ─► Supérieur (1 des 2 désignés ou remplaçant)
           ─► Gestionnaire (quantités accordées ≤ demandé et ≤ stock)
           ─► Valideur final ─► livraison (SORTIE, atomique) ─► réception (demandeur ou collègue)
           rejets : Supérieur/Gestionnaire → demandeur ; Valideur final → Gestionnaire (lot D)
                                                  │
COMMANDES : préparation ─► soumission (Gestionnaire) ─► Validateur commande (valide / rejette)
           ─► réception(s) partielle(s) (ENTREE, jeton anti-rejeu) ─► « Réceptionnée »
                                                  │
STOCK : stock initial (coût figé au 1er mouvement) + ENTREE − SORTIE − REBUT
        stock_disponible (colonne, opérationnel)  ◄── paramétrage manuel (!)
VALORISATION : CMUP par date de mouvement ─► états PDF/Excel, fiche article
JOURNAUX : historique_demandes, historique_commandes, historique_roles,
           historique_entites, historique_superieurs, interims, corrections et
           régularisations du stock initial, mouvements de stock
TABLEAUX DE BORD : 8 espaces par rôle ; ÉTATS : 10 états PDF/Excel
```

**Point de structure majeur :** le stock existe sous **deux formes indépendantes** :
- `articles.stock_disponible`, utilisé pour attribuer, livrer et mettre au rebut, et pour les alertes ;
- le stock **recalculé** à partir du stock initial et des mouvements, utilisé par tous les états et la valorisation.

Elles ne restent égales que si **toute** variation passe par un mouvement, ce que le code ne garantit pas (§ 4.E).

---

## 4. Résultats détaillés par domaine

### A. Utilisateurs, rôles et habilitations

**Satisfaisant**
- **Droits centralisés :** `Capacites` sert de source unique, utilisée par les menus, les routes (`can:`) et les contrôleurs ; les politiques couvrent demandes et utilisateurs. Les routes directes ont été testées par la matrice d'accès.
- **Cycle de vie des comptes :** blocage et désactivation coupent les sessions et le jeton « se souvenir de moi ». Le compte et son historique sont conservés ; la fonction de supérieur est retirée, avec historique.
- **Rôle SuperAdmin :** seul un SuperAdmin attribue ou retire ce rôle. Le dernier SuperAdmin actif ne peut être ni désactivé, ni bloqué, ni supprimé.
- **Auto-décision interdite partout :** supérieur, gestionnaire, valideur final (SuperAdmin compris), et pour les commandes, soumetteur différent du validateur (décision 3.6).
- **Deux supérieurs désignés par entité, remplacements temporaires** (dates de début et de fin, révocation, mise en conformité des remplacements inter-entités). La validation est calculée **dynamiquement** sur l'entité actuelle du demandeur : un changement de supérieur ou d'affectation ne bloque pas les demandes en attente.
- **Consultant :** limité à son périmètre, aux commandes entièrement réceptionnées (liste, détail, URL directes, exports), sans aucune action.

**Points relevés**
- **Titulaire unique d'un rôle de décision** (anomalie de conception, E-04) : une demande créée par l'unique Gestionnaire, ou l'unique Valideur final, ne peut jamais franchir cette étape, puisque l'auto-décision est interdite. Il en va de même pour une commande soumise par un Gestionnaire qui serait aussi le seul Validateur commande.
  - Pour les supérieurs, le cas est signalé (message à la création, liste des entités à un seul validateur).
  - Pour les rôles Gestionnaire, Valideur final et Validateur commande, **rien ne le signale** : le tableau d'administration ne contrôle que des effectifs.
- **Blocage de compte non tracé** : seule la désactivation l'est (déjà connu, E4).

### B. Gestion des demandes

**Satisfaisant**
- **Création :**
  - une demande peut être créée même si le stock est insuffisant, avec un avertissement (D1) ;
  - seuls les articles du catalogue sont acceptés, c'est-à-dire paramétrés et non archivés (D2) ;
  - un article ne peut figurer qu'une fois dans une demande ;
  - les quantités sont des entiers d'au moins 1.
- **Soumission :** réservée au propriétaire, au statut « En préparation », avec au moins un article ; la nouvelle soumission est journalisée.
- **Quantités accordées :**
  - elles ne dépassent jamais la quantité demandée ni le stock au moment de l'attribution, sous verrou ;
  - une quantité de 0 est permise ;
  - toute modification d'une quantité déjà accordée exige un motif et est journalisée (anciennes et nouvelles valeurs) ;
  - les quantités sont conservées après un rejet (D4).
- **Livraison** (le point le plus solide de l'application) :
  - intégrale ou refusée ;
  - transaction, verrous de la demande, des lignes et des articles, contrôle préalable de tout le stock, décrément conditionnel ;
  - unique, avec double garde (indicateur et mouvement existant).
- **Réception :** confirmée par le demandeur ou un collègue de la même agence ou du même département, avec un commentaire obligatoire.
- **Journal :** journal complet en ajout seul, motif actif identifiable, visibilité par périmètre, tri chronologique.

**Points relevés**
- **E-05 (anomalie avérée) :** une demande créée sans objet provoque une **erreur technique (HTTP 500)**. Aucune validation n'existe côté serveur, alors que la colonne est obligatoire.
- **M-01 (règle à arbitrer) :** tant que le supérieur n'a pas validé, le demandeur peut **modifier, ajouter ou supprimer des lignes d'une demande déjà soumise**, sans aucune trace (essai : quantité 2 → 40 au statut « En attente supérieur », aucun événement de journal). C'est la règle N01 validée (« modifiable tant que le supérieur n'a pas validé »), mais le supérieur peut décider sur une demande différente de celle qu'il a ouverte.
- **M-02 (anomalie de conception) :** si toutes les quantités accordées valent 0, la « livraison » réussit **sans aucun mouvement**. La demande passe « En attente réception demandeur », qui doit alors confirmer une réception de rien. Aucun statut de clôture sans livraison n'existe.
- **M-03 (anomalie avérée) :** un SuperAdmin peut **archiver une demande à n'importe quelle étape**, y compris soumise ou en attente de livraison, sans contrôle d'état, sans motif et **sans événement de journal**. La demande disparaît des listes.
- **M-06 (recommandation) :** une demande livrée mais jamais confirmée reste indéfiniment en attente de réception ; il n'existe ni relance ni clôture. Aucune notification métier n'existe, ni courriel ni alerte hors tableau de bord.
- **F-01 :** le statut « En attente accord demandeur » est inatteignable (aucune transition n'y mène), et `DemandeController::destroyArticle` n'est relié à aucune route. Code mort, sans risque.

### C. Circuit de validation des demandes

**Satisfaisant**
- **Deux supérieurs** : l'un ou l'autre valide.
- **Le valideur demandeur** est exclu de la décision sur sa propre demande.
- **Remplaçant temporaire :**
  - valable uniquement pendant ses dates (début au plus tôt le jour même) ;
  - révocable avec motif ;
  - l'incumbent reprend ses droits automatiquement à la fin, puisque le calcul est fait à chaque requête ;
  - les remplacements non conformes peuvent être révoqués par une commande de mise en conformité.
- **Historiques :** désignations (`historique_superieurs`), affectations (`historique_entites`), rôles (`historique_roles`) et remplacements sont conservés.
- **Absence ou désactivation d'un supérieur :** l'autre désigné valide ; s'il n'y en a plus, il suffit de désigner un nouveau titulaire ou un remplaçant pour débloquer les demandes en attente, qui ne sont pas rattachées nominativement.

**Point relevé**
- Le cas du titulaire unique d'un rôle est décrit en E-04.

### D. Gestion des commandes

**Satisfaisant**
- **Préparation :** réservée au Gestionnaire et au SuperAdmin ; modification seulement « En préparation » (Q2), pour l'en-tête comme pour les lignes.
- **Soumission :** le montant doit être entièrement réparti ; transaction et journal.
- **Validation et rejet :** motif obligatoire, auteur et date, retour au Gestionnaire, correction puis nouvelle soumission ; l'historique est conservé ; onglets par dernière décision.
- **Réception :**
  - partielle possible, jamais au-delà du reste à recevoir ;
  - **jeton à usage unique** contre la double réception ;
  - transaction et verrous ;
  - mouvement ENTREE valorisé au prix de la ligne.
- **Visibilité :** le Validateur commande ne voit jamais une commande en préparation ; le Consultant ne voit que les commandes entièrement réceptionnées.

**Points relevés**
- **E-02 (anomalie de conception, élevé) :** aucune fonction ne permet de **solder** une commande partiellement reçue (reliquat abandonné) ni d'**annuler** une commande validée jamais livrée. Archiver une commande validée est interdit. Une telle commande reste donc « Validée » pour toujours :
  - elle est invisible du Consultant ;
  - son montant reste compté dans les commandes validées ;
  - son reliquat reste « à recevoir » dans les indicateurs.
- **M-03 (bis) :** l'archivage d'une commande non validée, par le SuperAdmin, n'est pas journalisé.
- **C-03 :** la date de réception est libre (voir F).

### E. Gestion des stocks

**Satisfaisant**
- **Sorties de livraison et entrées de réception :** atomiques, verrouillées, uniques, avec leur origine (`source_type`, `source_id`, référence).
- **Stock initial :** il ne peut plus être négatif ; les anciens stocks négatifs se régularisent par une opération tracée (motif, auteur, journal).
- **Stock disponible :** il ne passe jamais sous zéro **par une livraison** (décrément conditionnel).

**Anomalies**
- **C-01 (critique, avérée) : paramétrage libre du stock.** La fenêtre « Paramétrage » (`ArticleController::update`, voie `stock_initial`) enregistre **tel quel** le `stock_disponible` saisi :
  - aucune validation (une valeur négative est acceptée : essai −7) ;
  - aucun mouvement, aucun motif, aucun journal.
  Elle permet aussi de **modifier le stock initial positif après des mouvements**. Conséquences mesurées : le stock opérationnel (15) et le stock des états (55) divergent. Les attributions et les livraisons se fondent sur une valeur que les états et la valorisation ignorent, et l'écart n'est ni expliqué ni détectable.
- **C-02 (critique par effet, oubli fonctionnel) : aucun inventaire ni ajustement.** Un écart physique ne peut être corrigé que par C-01, donc sans trace. Les types `INVENTAIRE` et `AJUSTEMENT` sont prévus dans `OrigineMouvement`, mais ignorés par la valorisation (« sens non défini »).
- **E-01 (élevé, avérée par lecture du code) : mise au rebut non atomique.** `miseRebut` lit le stock, le décrémente, puis crée le mouvement :
  - **sans transaction ni verrou** ;
  - deux opérations simultanées (rebut contre livraison, ou deux rebuts) peuvent faire passer le stock sous zéro ;
  - une erreur entre le décrément et la création du mouvement laisse un stock diminué sans mouvement.
  C'est la seule opération de stock non protégée.
- **Transferts entre sites :** non prévus. C'est cohérent avec un stock unique, à confirmer (§ 11).

### F. Valorisation et CMUP

**Satisfaisant**
- **Source unique** (`Valorisation`) pour tous les états PDF et Excel et la fiche article.
- **CMUP** recalculé à chaque entrée ; sortie et rebut au CMUP avant mouvement.
- **Stock initial :** son coût est figé au premier mouvement ; une correction exceptionnelle est possible (permission dédiée, motif, journal).
- **Coûts absents :** jamais inventés (« — », total partiel signalé par un astérisque, limites listées).
- **Totaux :** ils s'équilibrent au franc près ; les états Excel et PDF sont identiques (lot F).

**Anomalie**
- **C-03 (critique, avérée) : dates libres et recalcul rétroactif.** La valorisation traite les mouvements par **date de mouvement**. Or :
  - la date de réception d'une commande est libre (essais : 01-01-2020, avant la date de la commande, et 01-01-2099 acceptées) ;
  - celle d'une mise au rebut aussi (31-12-2099 acceptée).
  Une entrée antidatée s'intercale avant des sorties déjà valorisées et **change leur coût** : essai, CMUP d'une sortie du 01-02 passé de **100 à 200** après saisie d'une réception au 20-01. Un état déjà édité et transmis ne se reproduit donc plus à l'identique, ce qui contredit le principe validé « aucune entrée future ne recalcule les coûts historiques ». Une date future crée en outre un stock « à venir » qui fausse les états des périodes en cours.
- **Dépendance avec C-01 :** les états ignorent les écarts introduits par la réécriture du stock ; la valeur valorisée n'est donc plus celle du stock réel.

### G. Référentiels

**Satisfaisant**
- **Articles :**
  - codification par type (`TYPE_suffixe`), contrôlée côté serveur ;
  - unicité ;
  - anciens codes conservés ;
  - codes des types contrôlés et verrouillés dès qu'ils servent de préfixe.
- **Codes retirés :** la suppression des codes de catégories, services et fournisseurs (lots F et G) a été faite **sans dépendance cassée**. Aucune relation ni aucun état ne les utilisait ; les colonnes sont devenues facultatives (migrations à appliquer au déploiement).
- **Agences :** archivage par un service dédié (`StructureOrganisationnelle`), avec garde-fous.

**Anomalies et recommandations**
- **E-03 (élevé, avérée) : suppression physique des services et départements**, alors que ces tables ont une colonne `archiver` :
  - supprimer un service auquel des agents sont rattachés provoque une **erreur technique (HTTP 500)**, par la contrainte de clé étrangère ;
  - supprimer un département **supprime en cascade tous ses services**, sans avertissement (essai) ;
  - les historiques d'affectation qui référencent ces entités perdent leur cible.
- **M-04 (recommandation) :** on peut archiver un article encore en stock (essai : 50 unités) ou présent dans des demandes et commandes en cours, sans contrôle ni avertissement ; idem pour une catégorie ou un type portant des articles actifs. Les données restent cohérentes, puisque l'archivage n'est pas une suppression, mais le stock archivé disparaît du catalogue.
- **M-05 (recommandation) :** les modifications des référentiels ne sont pas journalisées :
  - prix, seuil de sécurité et libellés des articles ;
  - catégories, types, fournisseurs, agences, départements et services.
  La seule exception est la correction du coût du stock initial.
- **F-03 :** l'autorisation `categorie-manage` (bouton « Modifier » de la fiche catégorie) n'existe pas. Elle est conservée sur votre décision du lot G.

### H. Tableaux de bord et états

**Satisfaisant**
- **8 espaces par rôle**, données limitées au périmètre : aucun montant ni aucun stock pour le Supérieur ou le Valideur final. Les indicateurs sont calculés sur les mêmes définitions que les listes (rejets actuels, délais en jours ouvrés, jours fériés). La zone financière est réservée aux rôles habilités.
- **10 états** (période, regroupements, CMUP) cohérents entre eux et avec la fiche article.

**Points relevés**
- **Deux définitions du stock** selon l'écran : les alertes de stock et la fiche article utilisent `stock_disponible`, les états le stock recalculé. Elles divergent dès C-01 (cf. § 3).
- **Montant des commandes validées** gonflé par les commandes non soldables (E-02).

### I. Traçabilité

**Tracé de façon satisfaisante** (auteur, date, objet, statut avant et après, motif) :
- toutes les décisions sur les demandes et les commandes ;
- les livraisons, avec leurs lignes, et les réceptions ;
- les rôles, les affectations, les désignations de supérieurs et les remplacements ;
- les désactivations ;
- les corrections du coût du stock initial et les régularisations du stock initial ;
- les mouvements de stock, avec leur origine.

**Insuffisamment tracé**

| Opération | Situation | Gravité |
|---|---|---|
| Réécriture du stock disponible et du stock initial positif (paramétrage) | Aucune trace | Critique (C-01) |
| Archivage d'une demande ou d'une commande | Aucune trace | Moyen (M-03) |
| Modification des lignes d'une demande soumise | Aucune trace | Moyen (M-01) |
| Modification des référentiels | Aucune trace | Moyen (M-05) |
| Blocage et déblocage d'un compte | Aucune trace (déjà connu) | Faible |
| Suppression d'un service ou d'un département | Disparition physique | Élevé (E-03) |

---

## 5. Tableau des anomalies et améliorations

Légende : **A** = anomalie avérée (constatée), **C** = anomalie de conception (oubli ou situation non couverte), **R** = recommandation, **D** = règle à arbitrer.

| ID | Niveau | Nature | Module | Problème | Fonctionnement actuel | Attendu métier | Conséquence | Recommandation | Dépendances |
|---|---|---|---|---|---|---|---|---|---|
| C-01 | **Critique** | A | Stock | Réécriture libre du stock | Le paramétrage enregistre `stock_disponible` saisi (négatif compris) et accepte un nouveau stock initial positif après des mouvements, sans mouvement, motif ni journal | Toute variation de stock passe par un mouvement tracé | Stock opérationnel ≠ stock des états (15 contre 55) ; livraisons fondées sur une valeur non justifiée ; écarts indétectables | Retirer la saisie du stock disponible (lecture seule), verrouiller le stock initial après le premier mouvement et passer par la régularisation tracée existante ; diagnostic en lecture seule des écarts | C-02 |
| C-02 | **Critique** (par effet) | C | Stock | Pas d'inventaire ni d'ajustement | Types prévus, non implémentés ; ignorés par la valorisation | Constat d'inventaire et ajustement ± tracé (motif, auteur), valorisé | Seule correction possible : C-01, sans trace | Implémenter l'ajustement d'inventaire (D-01) | C-01, F |
| C-03 | **Critique** | A | Stock, valorisation | Dates de mouvement libres et recalcul rétroactif du CMUP | Réception et rebut acceptent toute date (passée lointaine, antérieure à la commande, future) ; CMUP recalculé par date | Les coûts déjà valorisés ne changent plus ; pas de mouvement futur | États historiques non reproductibles (CMUP 100 → 200) ; stock futur | Interdire les dates futures et toute date antérieure au dernier mouvement de l'article (ou à une date de clôture) ; réception postérieure ou égale à la date de commande (D-02) | — |
| E-01 | **Élevé** | A (code) | Stock | Mise au rebut non atomique | Lecture, décrément puis mouvement sans transaction ni verrou | Même protection que la livraison | Stock négatif possible en concurrence ; décrément sans mouvement en cas d'erreur | Transaction, verrou de l'article, décrément conditionnel, journal | — |
| E-02 | **Élevé** | C | Commandes | Ni solde ni annulation d'une commande validée | Reste « Validée » indéfiniment | Solde du reliquat ou annulation, avec motif et journal | Commandes « fantômes » ; invisibles du Consultant ; indicateurs financiers gonflés | Action « Solder » et « Annuler (non reçue) » réservée, motivée, journalisée (D-03) | Tableaux de bord |
| E-03 | **Élevé** | A | Organisation | Suppression physique des services et départements | Erreur technique si des agents sont rattachés ; cascade des services | Archivage, comme pour les agences | Erreur pour l'utilisateur ; perte silencieuse de services | Archivage par le service `StructureOrganisationnelle`, refus motivé si des agents sont rattachés | — |
| E-04 | **Élevé** | C | Habilitations | Titulaire unique d'un rôle de décision | Sa propre demande ou commande reste bloquée à l'étape correspondante, sans alerte | Toujours au moins une personne habilitée et autorisée à décider | Blocage du circuit | Contrôle et alerte d'administration (rôles à titulaire unique) ; règle d'organisation (D-05) | — |
| E-05 | **Moyen** | A | Demandes | Demande sans objet : erreur technique | HTTP 500 | Message de validation | Erreur affichée à l'utilisateur | Validation serveur (`objet` obligatoire) | — |
| M-01 | **Moyen** | D | Demandes | Lignes modifiables après soumission, sans trace | Autorisé jusqu'à la validation du supérieur (N01) | À décider : figer à la soumission, ou tracer | Le supérieur peut valider une demande modifiée après sa consultation | D-04 | — |
| M-02 | **Moyen** | C | Demandes | Livraison « à vide » | Toutes les quantités accordées à 0 : « livrée », réception attendue | Clôture sans livraison (ou refus) | Statut trompeur ; réception de rien à confirmer | Statut ou issue « Clôturée sans livraison » (D-06) | — |
| M-03 | **Moyen** | A | Demandes, commandes | Archivage sans contrôle d'état ni journal | Possible à toute étape (demandes), non tracé | Motif et journal ; interdit après livraison | Disparition non expliquée d'un dossier en cours | Motif, journal, contrôle d'état | — |
| M-04 | **Moyen** | R | Référentiels | Archivage d'un article en stock ou engagé | Sans contrôle | Avertissement ou refus | Stock « caché » hors catalogue | Avertir ou refuser si stock > 0 ou si des demandes ou commandes sont en cours | — |
| M-05 | **Moyen** | R | Traçabilité | Référentiels non journalisés | Aucune trace | Journal des modifications sensibles (prix, seuils) | Pas d'explication des écarts de prix | Journal léger (avant/après, auteur) | — |
| M-06 | **Moyen** | R | Demandes | Pas de relance ni de clôture des réceptions ; aucune notification | Attente indéfinie | Relance ou clôture, notifications | Dossiers ouverts indéfiniment ; circuits lents | Notifications (courriel ou in-app) et relance planifiée (D-07) | Tâches planifiées |
| F-01 | Faible | R | Code | Statut « En attente accord demandeur » inatteignable ; `destroyArticle` non routé | Code mort | — | Confusion de maintenance | Nettoyage | — |
| F-02 | Faible | R | Interface | Page de profil Breeze, copies de vues | Conservées (décision du lot G) | — | Maintenance | Nettoyage ultérieur | — |
| F-03 | Faible | R | Autorisations | `categorie-manage` inexistante | Bouton « Modifier » jamais affiché sur la fiche | — | Confort | Arbitrage (conservé au lot G) | — |
| F-04 | Faible | R | Performance | Liste des mouvements entièrement chargée | `MouvementStock::...->get()` | Pagination ou filtrage | Lenteur à volume élevé | Pagination côté serveur | — |

---

## 6. Scénarios métier vérifiés

| # | Scénario | Résultat | Constat |
|---|---|---|---|
| 1 | Demande normale (création → supérieur → gestionnaire → valideur final → livraison → réception) | **Conforme** | Couvert de bout en bout par les tests existants ; journal complet ; stock décrémenté une seule fois |
| 2 | Stock insuffisant | **Conforme** | Création permise avec avertissement ; attribution plafonnée au stock ; livraison refusée intégralement si le stock a baissé entre-temps |
| 3 | Rejet puis nouvelle soumission | **Conforme** | Quantités conservées ; motif actif ; historique complet ; rejet final renvoyé au Gestionnaire |
| 4 | Supérieur absent, désactivé ou remplacé | **Conforme**, sauf titulaire unique | L'autre désigné ou le remplaçant (dans ses dates) valide ; reprise automatique à la fin ; titulaire unique signalé pour les supérieurs, mais pas pour les autres rôles (E-04) |
| 5 | Réception d'une commande | **Conforme**, réserve sur les dates | Atomique, non rejouable, reliquat suivi ; date libre (C-03) ; reliquat jamais soldable (E-02) |
| 6 | Sortie concurrente | **Conforme pour la livraison**, **non conforme pour le rebut** | Livraison : verrou et décrément conditionnel. Rebut : aucune protection (E-01) |
| 7 | Inventaire avec écart | **Non couvert** | Aucune fonction ; seule voie : réécriture non tracée du stock (C-01, C-02) |
| 8 | Coût historique (entrées et sorties à différentes dates) | **Conforme si les dates sont saisies dans l'ordre**, **non conforme sinon** | Une réception antidatée change le CMUP d'une sortie passée : 100 → 200 (C-03) |
| 9 | Changement d'affectation | **Conforme** | Périmètre recalculé, historique d'entité conservé, demandes en attente reprises par les supérieurs de la nouvelle entité |
| 10 | Incident pendant une opération | **Conforme** pour la livraison, la réception, la soumission et les décisions (transactions) ; **non conforme** pour le rebut (E-01) | — |
| 11 | Valideur ou gestionnaire unique demandeur | **Bloquant** | E-04 |
| 12 | Fournisseur qui ne livre jamais le reliquat | **Bloquant** | E-02 |
| 13 | Création d'une demande sans objet | **Erreur technique** | E-05 |
| 14 | Toutes les quantités accordées à 0 | **Incohérent** | M-02 |
| 15 | Suppression d'un service avec agents, ou d'un département | **Erreur ou cascade** | E-03 |
| 16 | Archivage d'une demande soumise par le SuperAdmin | **Non tracé** | M-03 |

Les scénarios 5 à 8 et 11 à 16 ont été **reproduits sur `gestok_test`** par un test isolé, hors dépôt. Valeurs mesurées :
- stock 999 puis −7 accepté ;
- stock initial modifié après mouvements ;
- écart 15 / 55 ;
- CMUP 100 → 200 ;
- réceptions au 01-01-2020 et au 01-01-2099 acceptées ;
- rebut au 31-12-2099 accepté ;
- HTTP 500 sans objet ;
- quantité 2 → 40 après soumission sans événement ;
- livraison à vide ;
- archivage sans événement ;
- HTTP 500 et cascade de suppression ;
- article en stock archivé.

---

## 7. Risques fonctionnels

| Risque | Source | Probabilité | Impact |
|---|---|---|---|
| Stock réel différent du stock géré et valorisé | C-01, C-02 | **Élevée** : la fenêtre de paramétrage est utilisée au quotidien | Erreurs de livraison, valorisation fausse, écarts inexpliqués |
| États comptables non reproductibles | C-03 | Moyenne (saisie d'une réception oubliée) | Incohérence financière, perte de confiance dans les états |
| Stock négatif par mise au rebut concurrente | E-01 | Faible | Stock incohérent |
| Commandes ouvertes indéfiniment | E-02 | **Élevée** (livraisons partielles courantes) | Indicateurs financiers faux, suivi fournisseur impossible |
| Blocage d'un circuit | E-04 | Moyenne (petites équipes) | Demandes ou commandes immobilisées |
| Perte d'entités organisationnelles | E-03 | Faible | Rattachements perdus, erreurs |
| Contestation d'une décision | M-01, M-03, M-05 | Faible à moyenne | Absence de preuve |

---

## 8. Fonctionnalités satisfaisantes à conserver

- **Circuit des demandes :**
  - rejets différenciés ;
  - quantités conservées et modifications motivées ;
  - livraison intégrale atomique et unique ;
  - confirmation de réception par le demandeur ou un collègue ;
  - journal en ajout seul.
- **Circuit des commandes :** séparation soumission et validation ; rejet motivé avec correction ; réceptions partielles idempotentes ; onglets par dernière décision.
- **Habilitations :** capacités centralisées ; politiques ; interdiction de l'auto-décision ; protection du dernier SuperAdmin ; blocage et désactivation sûrs.
- **Validation hiérarchique :** deux supérieurs désignés ; remplacements datés, révocables et mis en conformité ; calcul dynamique du périmètre.
- **Valorisation :** CMUP sans valeur inventée ; coût du stock initial figé ; régularisations tracées ; états PDF et Excel identiques ; présentation des limites des données.
- **Référentiels :** codification des articles par type, contrôlée côté serveur, et codes de types verrouillés.
- **Commandes de diagnostic en lecture seule :** prérequis, stocks initiaux négatifs, coûts, double comptage, organisation, codes de types.
- **Couverture de tests :** 989 tests, dont de nombreux parcours de bout en bout.

---

## 9. Recommandations priorisées

1. **C-01 :** rendre le stock disponible non modifiable par le paramétrage, et figer le stock initial après le premier mouvement en renvoyant vers la régularisation tracée existante. Ajouter une commande de diagnostic, en lecture seule, des écarts entre `stock_disponible` et le stock recalculé.
2. **C-02 :** créer l'**ajustement d'inventaire** : quantité constatée, écart calculé, motif obligatoire, auteur, mouvement ± tracé et valorisé (règle à arbitrer, D-01).
3. **C-03 :** contrôler les **dates de mouvement** (D-02).
4. **E-01 :** aligner la mise au rebut sur la livraison : transaction, verrou, décrément conditionnel.
5. **E-02 :** **solder** et **annuler** une commande validée, avec motif et journal (D-03).
6. **E-03 :** remplacer la suppression des services et départements par un **archivage** contrôlé.
7. **E-04 :** **alerter** l'administrateur lorsqu'un rôle de décision n'a qu'un titulaire actif ; fixer la règle d'organisation (D-05).
8. **E-05 :** rendre l'objet de la demande obligatoire côté serveur.
9. **M-01 à M-06 :** selon les arbitrages (§ 11).

---

## 10. Feuille de route proposée

| Lot | Contenu | Priorité | Prérequis |
|---|---|---|---|
| **H : intégrité du stock** | C-01, C-02 (après D-01), C-03 (après D-02), E-01, diagnostic des écarts | **Avant la mise en production** | Arbitrages D-01 et D-02 ; diagnostic des écarts sur la base réelle (lecture seule) avant tout ajustement |
| **I : clôture des circuits** | E-02 (après D-03), E-03, E-04 (alerte), E-05, M-02 (après D-06), M-03 | **Avant la mise en production** | Arbitrages D-03, D-05 et D-06 |
| **J : traçabilité et confort** | M-01 (selon D-04), M-04, M-05, M-06 (selon D-07), F-04 | Après la mise en production possible | — |
| **K : nettoyage** | F-01, F-02, F-03 | Faible | Décision sur le profil Breeze et l'autorisation des catégories |

Chaque lot suit la méthode des lots précédents : audit court, décisions, tests ciblés, suite complète, rapport, puis commit sur autorisation.

---

## 11. Points nécessitant une décision métier

| ID | Question | Options |
|---|---|---|
| **D-01** | Inventaire et ajustement | (a) Ajustement article par article, motivé, valorisé au CMUP courant pour une sortie et au CMUP courant (ou à un prix saisi) pour une entrée ; (b) campagne d'inventaire complète, avec période et validation par un second acteur. Qui peut ajuster ? Faut-il une double validation au-delà d'un seuil ? |
| **D-02** | Dates des mouvements | (a) Date du jour uniquement ; (b) date passée autorisée, mais jamais avant le dernier mouvement de l'article ni avant la date de commande, et jamais future ; (c) notion de période close. **L'option (b) préserve les coûts historiques sans bloquer les saisies tardives du jour.** |
| **D-03** | Commandes non soldées | Qui peut solder ou annuler (Gestionnaire ou Validateur commande) ? Avec motif ? La commande soldée devient-elle visible du Consultant comme « Clôturée » ? Comment traiter son montant dans les indicateurs ? |
| **D-04** | Modification après soumission (règle N01) | (a) Conserver et **tracer** chaque modification ; (b) figer la demande dès la soumission (correction seulement après un rejet). Conséquence de (b) : le demandeur doit demander un rejet pour corriger. |
| **D-05** | Titulaires des rôles de décision | Exiger au moins deux titulaires actifs (Gestionnaire, Valideur final, Validateur commande), ou prévoir un suppléant désigné (comme pour les supérieurs) ? |
| **D-06** | Demande à quantités toutes nulles | Clôture automatique « Sans livraison » à l'étape du Gestionnaire, ou refus de transmettre au valideur final ? |
| **D-07** | Notifications et relances | Canaux (courriel, interne), destinataires, délai de relance des réceptions non confirmées ; clôture automatique au-delà d'un délai ? |
| **D-08** | Transferts entre sites | Le stock reste-t-il unique, ou faut-il un stock par agence ? (Non prévu aujourd'hui ; cela changerait profondément le modèle.) |

---

## 12. Conclusion : niveau de maturité fonctionnelle

| Domaine | Maturité |
|---|---|
| Habilitations, comptes, validation hiérarchique | **Bonne** : cohérente, robuste, bien testée |
| Circuit des demandes | **Bonne**, avec réserves moyennes (E-05, M-01 à M-03) |
| Circuit des commandes | **Correcte** ; **manque la clôture** (E-02) |
| Valorisation et états | **Bonne dans sa conception** ; **exactitude dépendante** de C-01 et C-03 |
| **Intégrité du stock** | **Insuffisante** : réécriture non tracée, pas d'inventaire, rebut non protégé, dates libres |
| Traçabilité | **Bonne** pour les décisions ; **lacunes** sur le stock, les archivages et les référentiels |

**Diagnostic :** GESTOK est un outil **cohérent et largement abouti pour piloter les demandes, les validations et les commandes**. Ses règles de décision sont solides et bien protégées. **Il reste des lacunes métier importantes sur la gestion du stock lui-même** : la quantité en stock peut être modifiée sans trace, aucun inventaire n'est possible, et les dates libres rendent la valorisation historique instable. Pour un logiciel de gestion de stock, ces points conditionnent la fiabilité de toutes les autres fonctions (livraisons, états, montants).

**Recommandation :** ne pas mettre en production tant que les lots **H** (intégrité du stock) et **I** (clôture des circuits) ne sont pas réalisés. Les tests automatisés passent, mais ils ne couvrent pas les cas révélés par cet audit. Ces deux lots portent sur des corrections ciblées : ils ne remettent en cause aucune décision validée et ne nécessitent aucune refonte.

# GESTOK : audit et propositions de tableaux de bord par rôle

**Date :** 30/11/2026

**Statut :** **propositions soumises à validation.** Aucun tableau de bord fonctionnel n'est remplacé ; aucune vue opérationnelle n'est modifiée.

**Maquettes isolées** (HTML et CSS sans dépendance, données fictives), dans `docs/maquettes-tableaux-de-bord/` :
- page d'entrée : `index.html` ;
- maquettes : `1-demandeur.html`, `2-superieur.html`, `3-gestionnaire.html`, `4-consultant.html`, `5-administration.html` ;
- captures : dossier `captures/`.

Ouvrez `index.html` dans un navigateur : aucune connexion à l'application n'est nécessaire.

---

## 1. Audit des tableaux de bord existants

### 1.1 Aiguillage actuel

Route `GET /dashboard`, `DashboardController::index`. Les droits sont contrôlés côté serveur (décision E10).

| Profil | Condition (`app/Autorisation/Capacites.php`) | Écran |
|---|---|---|
| Compte sans rôle | — | Redirection vers le profil, avec message |
| Gestionnaire, SuperAdmin, Admin, ValidateurCommande, **Superieur**, ValidateurDemande | `voir-tableau-de-bord-global` | `dashboard.blade.php`, version « globale » |
| Consultant | `voir-tableau-de-bord-consultation` | `dashboard.blade.php`, version « consultation » (`tableauConsultation`) |
| Demandeur seul | — | `accueil.blade.php` : message d'accueil et deux boutons, sans données |

### 1.2 Indicateurs et données transmises

| Élément | Global | Consultation | Définition dans le code |
|---|---|---|---|
| « Utilisateurs » | oui | non | `User::count()` |
| « Demandes » | oui | oui (entité) | Demandes non archivées au statut « Livrée - Demande clôturée » |
| « Commandes » | oui | oui | Commandes non archivées avec `livraison = 1` |
| « Montant commandes » | oui | non | Somme de `montant` |
| Stock critique (compteur, carte en commentaire) et liste « Articles critiques » | oui | oui | `stock_disponible <= stock_securite` |
| « Dernières demandes » et « Dernières commandes » | oui | oui | 5 dernières clôturées ; 5 dernières livrées |
| Top articles demandés | oui | oui (entité) | Somme des quantités demandées |
| Graphiques par mois (JSON transmis) | oui | oui | Nombre par `MONTH(date)` |

### 1.3 Constats

| N° | Constat | Traitement |
|---|---|---|
| T1 | **Montant des commandes** : les commandes archivées étaient incluses | **Corrigé** (`archiver = 0`) |
| T2 | **Stock critique** : les articles archivés étaient comptés et listés | **Corrigé** |
| T3 | **Top articles** : demandes archivées et lignes archivées incluses ; regroupement par **libellé** (deux articles de même libellé additionnés) | **Corrigé** : demandes et lignes non archivées, regroupement par article |
| T4 | **Graphiques par mois** : les mois de **toutes les années** étaient additionnés (janvier 2025 + janvier 2026) ; archives incluses (global) | **Corrigé** : année en cours, hors archives |
| T5 | « Demandes clôturées » et « commandes livrées » | **Conformes** à la définition demandée ; testés : archives, rejets, en cours, validées non clôturées, commandes partielles ou non livrées exclues ; aucun doublon ; cartes cohérentes avec les listes |
| T6 | Les canevas des graphiques sont en commentaire dans la vue, mais le script `new Chart(…)` s'exécute et les **données sont transmises** | Signalé ; sans incidence de confidentialité (comptages). À traiter lors de la refonte |
| T7 | **Supérieur et ValidateurDemande** reçoivent le tableau « global » : nombre d'utilisateurs, montant des commandes, stocks | **Signalé, non modifié** (droits E10 validés). Les propositions 2 et 5 le règlent, sous réserve de validation |
| T8 | Le **demandeur** n'a aucun indicateur | Proposition 1 |
| T9 | Le gestionnaire voit les mêmes chiffres que l'administration : rien sur sa file de travail | Proposition 3 |
| T10 | « Utilisateurs » compte aussi les comptes bloqués et désactivés | **Ambigu, non modifié** : question Q2 |
| T11 | Stock critique : un article jamais paramétré (seuil 0, stock 0) est compté | **Ambigu, non modifié** : question Q3 |
| T12 | Performance : une requête par indicateur, sans pagination lourde ; `Article::cmp` n'est pas utilisé au tableau de bord. Risque faible aux volumes actuels | Les propositions s'appuient sur des agrégats SQL indexés (statut, archivage, journal) |

Les corrections T1 à T4 ne touchent **que** les requêtes (`DashboardController`). La présentation est inchangée.

## 2. Principes communs à toutes les propositions

- **Un tableau de bord par rôle**, centré sur la tâche suivante à accomplir ; 4 à 6 indicateurs au plus, chacun cliquable vers la liste détaillée qui l'explique (cohérence carte / liste).
- **Calculs côté serveur, par profil.** Une donnée non autorisée n'est ni calculée ni transmise (règle E10 étendue). Un utilisateur cumulant plusieurs rôles reçoit le tableau de bord de son rôle principal, avec des onglets pour ses autres rôles (question Q1).
- **Références métier** (`DEM-AAAA-NNNNNN`, numéro de bon de commande) et **liens par ULID**.
- **Mêmes composants visuels** que l'application : cartes, en-têtes `#0d6efd`, tableaux `#c3c3ee`, badges de statut existants. Pas de nouvelle bibliothèque (graphiques en SVG simple ou bibliothèque déjà chargée par la vue actuelle).
- **Archives exclues** de tous les indicateurs ; périodes explicites (« année en cours », « 30 derniers jours »).

## 3. Proposition 1 : demandeur (`1-demandeur.html`)

1. **Objectif :** savoir où en sont ses demandes et ce qu'il doit faire (corriger, confirmer une réception).
2. **Maquette :** `1-demandeur.html`, capture `captures/1-demandeur.png`.
3. **Indicateurs :**

| Indicateur | Définition |
|---|---|
| En préparation | Ses demandes non archivées au statut « En préparation », dont celles avec un rejet actif (journal) |
| En cours de validation | Statuts « En attente supérieur », « En attente gestionnaire », « En attente validation finale », détaillés par étape |
| À réceptionner | Statut « En attente réception demandeur » |
| Clôturées | Statut « Livrée - Demande clôturée », depuis le 1er janvier |

4. **Graphiques :** aucun ; une barre d'avancement par demande (cinq étapes) suffit.
5. **Listes :** « Mes demandes en cours » (numéro, objet, étape, avancement, dernière action) ; « Dernières activités » (journal de ses demandes) ; « Dernières demandes clôturées ».
6. **Raccourcis :** nouvelle demande, toutes mes demandes, corriger (rejet actif), confirmer une réception.
7. **Alertes :** bandeau rouge par rejet actif, avec motif, auteur et date.
8. **Filtres :** aucun, le volume est faible.
9. **Exclusions de sécurité :** stock, seuils, quantités disponibles, données d'autres demandeurs, montants. Aucune donnée de stock dans la réponse.
10. **Différence avec l'existant :** page d'accueil sans données, remplacée par un suivi.
11. **Avantages et limites :** moins de questions au gestionnaire, corrections plus rapides. Ajoute 4 requêtes simples par affichage.

## 4. Proposition 2 : supérieur (`2-superieur.html`)

1. **Objectif :** traiter les demandes de son périmètre sans retard.
2. **Maquette :** `2-superieur.html`.
3. **Indicateurs :**

| Indicateur | Définition |
|---|---|
| À valider | Demandes « En attente supérieur » de ses entités de validation et de ses remplacements en vigueur, hors ses propres demandes. Sous-total : celles qui attendent depuis plus de N jours ouvrés (Q4) |
| Rejetées en cours de correction | Rejets actifs du niveau supérieur dans son périmètre (même requête que l'onglet « Rejetées » corrigé) |
| Validées ce mois-ci | Événements `validation_superieur` du journal, dans son périmètre |
| Délai moyen de décision | Moyenne (soumission → décision du supérieur) sur 30 jours, calculée depuis le journal |

4. **Graphiques :** répartition des demandes de son périmètre par étape du circuit (six cases).
5. **Listes :** « À traiter en priorité », triée par ancienneté, avec les boutons Voir, Valider et Rejeter **seulement si le serveur l'autorise** ; « Vos dernières décisions ».
6. **Raccourcis :** liste à valider.
7. **Alertes :** demandes en attente au-delà du délai ; fin prochaine d'un remplacement temporaire.
8. **Filtres :** entité (titulaire ou remplacement).
9. **Exclusions de sécurité :** nombre d'utilisateurs, montants, stocks (actuellement visibles, constat T7). Sa propre demande apparaît sans bouton de décision.
10. **Différence avec l'existant :** le supérieur voit aujourd'hui le tableau global, sans sa file de validation.
11. **Avantages et limites :** priorisation claire et respect strict du périmètre. Le délai n'est fiable que pour les demandes soumises après la mise en place du journal (29/11/2026).

## 5. Proposition 3 : gestionnaire (`3-gestionnaire.html`)

1. **Objectif :** organiser la journée (attribuer, livrer, réceptionner, commander) et anticiper les ruptures.
2. **Maquette :** `3-gestionnaire.html`, capture `captures/3-gestionnaire.png`.
3. **Indicateurs :**

| Indicateur | Définition |
|---|---|
| Quantités à attribuer | Statut « En attente gestionnaire » |
| À livrer | Statut « En attente livraison » ; « bloquées » : au moins une quantité accordée supérieure au stock disponible actuel (la livraison serait refusée) |
| Réceptions en attente | Statut « En attente réception demandeur » |
| Commandes en préparation | Statut « En préparation », non archivées ; « prêtes » : montant des lignes égal au montant (règle existante de soumission) |
| Commandes à réceptionner | `validation = 1`, `livraison = 0`, non archivées |
| Ruptures et critiques | Articles non archivés au stock nul, ou au stock inférieur ou égal au seuil |

4. **Graphiques :** entrées et sorties des six derniers mois (quantités des mouvements par type).
5. **Listes :** « File de travail » triée par priorité (bloquée, ancienneté) ; « Alertes de stock » avec quantité accordée non livrée ; « Activité récente » (mouvements et journal).
6. **Raccourcis :** nouvelle commande, mouvements, états ; actions directes par ligne (attribuer, livrer, réceptionner), soumises aux politiques existantes.
7. **Alertes :** livraisons bloquées par le stock ; ruptures sur des articles demandés.
8. **Filtres :** étape, ancienneté, catégorie d'article.
9. **Exclusions :** administration des comptes, nombre d'utilisateurs ; montant global (question Q5).
10. **Différence avec l'existant :** tableau d'activité globale aujourd'hui ; proposition centrée sur les actions.
11. **Avantages et limites :** moins de navigation et anticipation des ruptures. L'indicateur « bloquée » ajoute une jointure lignes-articles sur les demandes « En attente livraison » (volume faible).

## 6. Proposition 4 : consultant (`4-consultant.html`)

1. **Objectif :** analyser les stocks et les mouvements, sans aucune action.
2. **Maquette :** `4-consultant.html`.
3. **Indicateurs :**

| Indicateur | Définition |
|---|---|
| Entrées et sorties de stock | Somme des quantités des mouvements ENTREE, puis SORTIE et REBUT, sur la période |
| Articles en stock critique | Articles non archivés au stock inférieur ou égal au seuil (dont ruptures) |
| Commandes réceptionnées | **Nombre** de commandes livrées, non archivées (jamais de montant) |
| Demandes clôturées | Demandes clôturées de **son entité** (règle N01 existante) |

4. **Graphiques :** entrées et sorties par mois (courbes) ; articles les plus demandés (son entité).
5. **Listes :** derniers mouvements avec leur origine lisible (DEM-…, BC-…, mise au rebut) ; accès aux états autorisés.
6. **Raccourcis :** les cinq états PDF et Excel autorisés.
7. **Alertes :** aucune, ce profil ne déclenche pas d'action.
8. **Filtres :** période, catégorie, article.
9. **Exclusions (ni calculées ni transmises) :** montant des commandes, nombre d'utilisateurs, données des comptes, boutons d'action.
10. **Différence avec l'existant :** ajoute l'analyse des mouvements et les filtres ; conserve les exclusions E10.
11. **Avantages et limites :** vraie utilité d'analyse. Les filtres exigent des agrégats paramétrés : prévoir les index sur `mouvement_stocks.date_mouvement` et `type` si le volume augmente.

## 7. Proposition 5 : Administrateur et SuperAdmin (`5-administration.html`)

1. **Objectif :** garantir le bon fonctionnement de l'organisation et du circuit, et disposer d'une synthèse globale.
2. **Maquette :** `5-administration.html`.
3. **Indicateurs :**

| Indicateur | Définition |
|---|---|
| Comptes actifs | Non désactivés, non bloqués ; détail : bloqués, désactivés |
| Demandes en cours | Non archivées, non clôturées |
| Demandes clôturées | Année en cours |
| Commandes livrées | Avec le nombre de commandes en attente de réception |
| Montant des commandes | Commandes non archivées de l'année en cours ; visibilité à arbitrer (Q5) |

4. **Graphiques :** répartition par étape du circuit (toute l'organisation) ; demandes et commandes par mois (année en cours).
5. **Listes :** dernières actions d'administration (historique des rôles, remplacements, blocages).
6. **Raccourcis :** utilisateurs, comptes sans rôle, remplaçants, organisation, import de comptes, états.
7. **Alertes :** entités sans supérieur habilité ; comptes sans rôle ; remplacements arrivant à échéance ; **état réel des protections en base** (résultat de `gestok:verifier-protections-base`).
8. **Filtres :** année, entité.
9. **Exclusions :** aucun bouton opérationnel (valider, livrer, réceptionner) : la séparation entre administration et gestion est préservée. L'interdiction de l'auto-validation reste appliquée dans les écrans métier.
10. **Différence avec l'existant :** ajoute la santé de l'organisation et du circuit, et des alertes d'administration.
11. **Avantages et limites :** détecte les blocages structurels (supérieur manquant). Quelques requêtes supplémentaires (structure organisationnelle), à mettre en cache si nécessaire.

## 8. Sources de données nécessaires

Toutes existent déjà : `demandes` (statut, archivage, dates), `historique_demandes` (délais, activité, rejets actifs), `article_demande`, `articles` (stock, seuil, archivage, `parametre_le`), `mouvement_stocks` (type, quantités, origine), `commandes`, `article_commande`, `users`, `historique_roles`, `interims_validation`, structure organisationnelle. **Aucune migration n'est nécessaire pour les maquettes.**

## 9. Questions métier

| N° | Question |
|---|---|
| Q1 | Utilisateur à plusieurs rôles (par exemple Gestionnaire et Demandeur) : un tableau de bord par rôle principal avec des onglets, ou une page combinée ? |
| Q2 | « Utilisateurs » (actuel) : compter tous les comptes, ou seulement les actifs (hors bloqués et désactivés) ? |
| Q3 | Stock critique : exclure les articles jamais paramétrés (seuil non défini) ? |
| Q4 | Délai d'alerte pour une demande en attente de décision : combien de jours ouvrés, et faut-il tenir compte des jours fériés ? |
| Q5 | Montant des commandes : réservé à l'Admin et au SuperAdmin, ou aussi au Gestionnaire ? Toutes les commandes non archivées, ou les seules commandes livrées ? |
| Q6 | Supérieur et ValidateurDemande : les retirer du tableau « global », comme le proposent les propositions 2 et 5 ? (Cela modifie l'affichage E10 validé.) |
| Q7 | Graphiques mensuels : année civile en cours, ou 12 derniers mois glissants ? (Corrigé provisoirement en année civile en cours.) |

## 10. Risques

- **Confidentialité :** chaque tableau de bord doit être calculé par un service distinct par profil, testé comme les tableaux actuels (absence des clés sensibles dans les données de la vue et dans le HTML).
- **Performance :** les compteurs se font par `COUNT` et `SUM` indexés ; le journal sert aux délais (index `demande_id`, `id`, `action`, `created_at` présents).
- **Cohérence :** chaque indicateur doit partager **la même requête** que la liste vers laquelle il mène (portées Eloquent communes), pour éviter les écarts carte / liste.

**Point d'arrêt :** aucune de ces propositions n'est implémentée. Nous attendons votre validation, éventuellement rôle par rôle.

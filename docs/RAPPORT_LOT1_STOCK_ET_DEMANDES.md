# GESTOK : évolution du module Demandes, lot 1 (stock, catalogue, quantités accordées)

**Date :** 29/11/2026

**Branche :** `feature/evolution-module-demandes`, créée depuis `feature/consultant-regles-acces` (`97c9a56`)

**Statut :** implémenté et testé en local (`gestok_test`). Aucun commit.

**Références :** `docs/AUDIT_DEMANDES_REJETS_ET_URL.md` (écarts S1 à S5).

---

## 1. Décisions appliquées

| Décision | Règle | Implémentation |
|---|---|---|
| **D1** | Le stock ne bloque plus le demandeur. Un avertissement informatif s'affiche, sans empêcher l'enregistrement | Les deux contrôles bloquants `quantite > stock_disponible` sont supprimés (ajout et modification d'une ligne). L'avertissement passe par un message flash `warning` |
| **D2** | Catalogue : articles paramétrés au moins une fois, non archivés, **quel que soit le stock** | Portée `Article::eligiblesCatalogue()` et méthode `estEligibleCatalogue()`. Le filtre `stock_disponible > 0` est supprimé. Contrôle côté serveur à l'ajout et au changement d'article |
| **D3** | La valeur du stock n'est jamais transmise au demandeur | Catalogue chargé avec `id` et `libelle` seulement. La fenêtre de modification des quantités accordées (qui contient le stock) n'est plus rendue que pour le gestionnaire qui peut l'ouvrir |
| **D4** | Quantité accordée ≤ quantité demandée, côté serveur | Contrôle ajouté dans `DemandeController::valider`, avant toute écriture, avec un message explicite |
| Livraison | Contrôle réel et atomique du stock | **Inchangée** (refus global, aucune livraison partielle, anti-rejeu, verrous) |

## 2. Définition retenue de « paramétré » (D2)

Un article est paramétré quand `prix_unitaire`, `stock_initial` et `stock_securite` sont renseignés. C'est exactement le critère du badge « Paramétré » de la liste des articles (`articles/index.blade.php`). Le paramétrage se fait par la fenêtre « Stock » de cette liste.

| Article | Proposé au demandeur ? |
|---|---|
| Jamais paramétré (prix absent) | Non, et refusé par requête directe |
| Paramétré, stock nul | **Oui** |
| Archivé | Non, et refusé par requête directe |
| Déjà présent sur une ligne, puis archivé | Reste présélectionné dans la fenêtre de modification de **sa** ligne, pour qu'on ne change jamais d'article par mégarde. Sa quantité reste corrigeable |

**Point à valider :** si le prix d'un article paramétré est effacé ensuite dans la fenêtre « Stock », l'article redevient « non paramétré » et sort du catalogue. Aucun indicateur « paramétré une fois » n'existe en base. L'ajouter serait une évolution de structure non demandée (§ 7).

## 3. Messages

| Situation | Message |
|---|---|
| Ajout d'une ligne | « Article ajouté à la demande. » (remplace le message inexact « … et stock mis à jour ») |
| Suppression d'une ligne | « Article retiré de la demande. » (même correction) |
| Modification d'une ligne | « Article modifié avec succès. » (inchangé) |
| Stock insuffisant (ajout ou modification) | Avertissement : « Le stock disponible est actuellement insuffisant pour la quantité demandée. Vous pouvez poursuivre votre demande : la disponibilité sera vérifiée lors de la livraison. » Il ne donne jamais la valeur du stock |
| Article hors catalogue (requête construite) | « Cet article n'est pas disponible au catalogue des demandes. » |
| Quantité accordée trop élevée | « La quantité accordée pour « {article} » ({x}) ne peut pas dépasser la quantité demandée ({y}). » |

L'avertissement s'affiche dans le gabarit commun `includes/master.blade.php`, sous le message de succès, avec la classe Bootstrap existante `alert alert-warning m-3`.

## 4. Fichiers modifiés

| Fichier | Modification |
|---|---|
| `app/Models/Article.php` | `scopeEligiblesCatalogue()` et `estEligibleCatalogue()` |
| `app/Http/Controllers/ArticleDemandeController.php` | `store` et `update` : blocage par le stock supprimé, éligibilité vérifiée côté serveur, avertissement (`avecAvertissementStock`), messages en constantes |
| `app/Http/Controllers/DemandeController.php` | `show` : catalogue par `eligiblesCatalogue()`, colonnes `id` et `libelle` seulement. `valider` : règle D4 |
| `resources/views/demandes/show.blade.php` | Fenêtre de modification d'une ligne : l'article actuel est toujours proposé. Fenêtre des quantités accordées : rendue une seule fois, pour le gestionnaire seulement (elle était rendue pour tout visiteur et pour chaque ligne) |
| `resources/views/includes/master.blade.php` | Affichage du message `warning` |
| `tests/Feature/L14/LignesDemandeTest.php` | Deux tests qui figeaient l'ancien blocage par le stock, réécrits selon D1. Messages mis à jour |

## 5. Constat corrigé au passage (D3)

La fenêtre « Modifier la quantité accordée » de la fiche, qui affiche la colonne « Disponible », était présente dans le HTML de **tous** les visiteurs de la fiche, demandeur compris. Elle était seulement masquée, et répétée pour chaque ligne. Le stock était donc transmis au navigateur du demandeur.

Le test `test_8_le_demandeur_ne_recoit_jamais_la_valeur_du_stock` échoue sur l'ancienne vue (contre-épreuve faite) et réussit sur la nouvelle.

## 6. Tests

**Fichier :** `tests/Feature/Evolution/Lot1StockEtCatalogueTest.php` (10 tests, scénarios 1 à 12).

| N° | Scénario | Test |
|---|---|---|
| 1 | Stock suffisant | `test_1_…` : ajout, aucun avertissement |
| 2 | Stock insuffisant | `test_2_…` : ajout et avertissement, aucun mouvement de stock |
| 3 | Stock nul | `test_3_…` |
| 4 | Ligne modifiée alors que le stock est devenu nul | `test_4_…` : article présélectionné, modification acceptée et avertissement |
| 5 à 7 | Catalogue : paramétré à stock nul proposé ; jamais paramétré et archivé exclus et refusés par requête directe | `test_5_6_7_…`, `test_7_…` |
| 8 | Valeur du stock jamais transmise au demandeur (fiches à 4 étapes, listes, tableau de bord, données de la vue) ; le gestionnaire conserve son affichage | `test_8_…` |
| 9 | Quantité accordée supérieure à la quantité demandée, par requête directe | `test_9_…` : refus sans écriture ; égalité acceptée |
| 10 et 11 | Livraison avec stock insuffisant : refus global, aucun mouvement, puis succès après réapprovisionnement | `test_10_11_…` |
| 12 | Messages affichés | `test_12_…` |

Les tests existants de livraison (`LivraisonDemandeTest`, `LivraisonConcurrenceTest`) passent sans modification de leur logique.

## 7. Points à valider

1. ~~**Borne côté navigateur de la saisie du gestionnaire.**~~ **Tranché (correctifs finaux, D3) :** la quantité accordée est désormais bornée au stock disponible, côté serveur et sous verrou. Ancien point : Le champ « Accordée » reste borné à `min(demandée, stock)`, comportement existant conservé. Le serveur impose désormais « accordée ≤ demandée », mais pas de borne de stock. Faut-il permettre au gestionnaire d'accorder plus que le stock du moment (livraison après réapprovisionnement) ? Aucune règle n'a été inventée.
2. **Article paramétré puis prix effacé :** voir § 2.

## 8. Mise à jour : correctifs finaux (29/11/2026)

Voir `docs/RAPPORT_CORRECTIFS_FINAUX.md`.

- **D3, quantité accordée ≤ stock disponible au moment de l'attribution :**
  - contrôle côté serveur, articles relus sous verrou, en plus de la règle « ≤ quantité demandée » (D4 du lot 1) ;
  - borne du formulaire : `min(demandée, max(stock, quantité déjà accordée))` ;
  - une quantité conservée après un rejet et non modifiée reste acceptée ;
  - la livraison garde son contrôle réel du stock, en tout ou rien.
- **Tests :** `CorrectifsFinauxTest` (scénarios 18 à 21, 23, 24) et `CorrectifsFinauxTransactionsTest` (22, concurrence réelle).

## 9. Mise à jour : anomalie A (30/11/2026)

- **Éligibilité persistante :** le point 2 du § 7 est réglé. `articles.parametre_le` mémorise le premier paramétrage complet ; un article non archivé déjà paramétré reste au catalogue même si son prix est effacé ensuite.
- **Voir :** `docs/RAPPORT_ANOMALIES_ET_TABLEAUX_DE_BORD.md`, § 1 A.


# GESTOK : lot H2, diagnostic du registre de stock (problème C-01)

| | |
|---|---|
| **Date** | 16-12-2026 |
| **Branche examinée** | `feature/etats-stock-cmup`, HEAD `6433588` (module Inventaires livré et validé sur MySQL, correctif 3065 compris) |
| **Nature** | Diagnostic seul : aucun code, aucune migration, aucune donnée modifiés ; aucun commit |
| **Références** | `docs/RAPPORT_H1_DIAGNOSTIC_STOCK.md` (H1), `docs/AUDIT_FONCTIONNEL_GLOBAL_GESTOK.md` (C-01), `docs/REEVALUATION_STOCK_INVENTAIRE_FEUILLE_DE_ROUTE.md` (§ 2), `docs/INVENTAIRE_GUIDE_FONCTIONNEL_ET_TECHNIQUE.md` |

**Méthode.**
- Lecture du code actuel.
- Nouvelle exécution, le 16-12-2026, du banc d'essai H1 (hors dépôt : `/tmp/claude-0/s/990126568979/scratchpad/h1/VerifH1Test.php`) sur la base de test isolée `gestok_test`.
- Inspection en lecture seule du schéma : déclencheurs, clés étrangères, index.

**Données réelles : non examinées.** Aucune copie de production n'est disponible dans cet environnement, et la production n'a pas été consultée. Les constats sur les données restent à établir avec les requêtes de l'annexe A, mises à jour pour les ajustements signés, sur une copie récente et en lecture seule.

---

## 0. Résumé

1. **C-01 est toujours entier.** Le paramétrage d'un article (fenêtre « Stock » de la liste des articles) écrit `stock_disponible` librement : positif, négatif, sans mouvement, sans journal, sans verrou. Il modifie aussi `stock_initial` après des mouvements, ce qui réécrit l'historique. La création d'un article accepte un `stock_disponible` arbitraire. Le banc du 16-12-2026 le reproduit à l'identique de H1 (R-01 à R-04).
2. **Le registre n'est pas protégé.** Rien, au niveau du modèle ni de la base, n'empêche d'écrire `stock_disponible`, ni de modifier ou de supprimer un mouvement (R-08). Seule l'origine d'un mouvement est immuable (déclencheur).
3. **Progrès depuis H1 :**
   - rebut transactionnel et verrouillé ;
   - ordre de verrouillage cohérent entre livraison, réception, rebut et inventaire ;
   - ajustements signés liés à leur ligne d'inventaire (unicité en base) ;
   - plancher des dates au comptage ;
   - **inventaire avec réalignement explicite et double validation** : c'est déjà la procédure de correction tracée des écarts.
4. **Cible recommandée** :
   - un service `RegistreStock`, seul point d'écriture ;
   - `stock_disponible` retiré des écritures libres et gardé par le modèle ;
   - `stock_initial` verrouillé après le premier mouvement ;
   - **invariant différentiel** : toute opération fait varier le registre et la projection du même montant, si bien que les écarts historiques sont conservés tels quels, sans réalignement automatique ; ils ne se résorbent que par l'inventaire.
5. **Aucune migration n'est indispensable** pour le cœur de H2 : les colonnes `sens` et `inventaire_ligne_id` existent déjà. Les migrations de protection en base (déclencheurs, cascades) sont recommandées mais soumises à décision (§ 7).

---

## 1. État actuel de l'architecture

### 1.1 Les deux formes du stock

| Forme | Définition | Utilisée par |
|---|---|---|
| **Registre** | `articles.stock_initial` (ouverture, non datée) + mouvements (`ENTREE` +, `SORTIE` et `REBUT` −, `AJUSTEMENT` ± selon `sens` ; anciens `AJUSTEMENT` sans sens ignorés) | États PDF et Excel, CMUP (`Valorisation`), inventaire (stock théorique, `LectureStock`) |
| **Projection** | `articles.stock_disponible` | Contrôles de livraison, de rebut et d'attribution ; listes ; tableaux de bord ; alertes ; inventaire (stock opérationnel affiché) |

Aucune contrainte ne relie les deux formes. Le module Inventaires les affiche côte à côte et permet de les réaligner explicitement.

### 1.2 Points d'entrée qui modifient le stock (état au 16-12-2026)

| # | Point d'entrée | Champs | Mouvement | Transaction et verrou | Journal | Évolution depuis H1 |
|---|---|---|---|---|---|---|
| W1 | `ArticleController::store` (`POST /articles`, `gerer-stock`) | **`stock_disponible` = saisie** (négatif accepté) ; `stock_initial` = 0 | **Non** | Non | Non | Inchangé : **C-01** |
| W2 | `ArticleController::update`, branche « Stock » (`PUT /articles/{article}`, `gerer-stock`) | **`stock_disponible`**, **`stock_initial`**, `prix_unitaire`, `stock_securite` | **Non** | **Non** | Non | Inchangé : **C-01** |
| W3 | `ArticleController::miseRebut` (`PUT /articles/{id}/rebut`) | `stock_disponible` −q (conditionnel) ; mouvement `REBUT` | Oui | **Oui** (verrou de l'article) | Non (le mouvement fait foi) | **Corrigé** (E-01) ; plancher du comptage |
| W4 | `DemandeController::livrer` | `stock_disponible` −q (conditionnel) ; `SORTIE` | Oui | Oui (demande, lignes, articles croissants) | Journal des demandes | Inchangé, conforme |
| W5 | `CommandeController::livrer` | `stock_disponible` +q ; `ENTREE` | Oui | Oui (commande, lignes, **articles croissants**) | Réceptions (jeton) | Ordre de verrouillage corrigé ; plancher du comptage |
| W6 | `RegularisationStockInitial::regulariser` (écran et commande) | `stock_initial` (négatif → ≥ 0) | Non | Oui | Journal dédié | Inchangé (modifie le registre sans la projection) |
| W7 | `GestionInventaires::valider` | `AJUSTEMENT` signé ; `stock_disponible` ± écart, ou réaligné | Oui (ajustement) | Oui (inventaire, lignes, articles croissants) | Journal des inventaires | **Nouveau**, conforme à la cible |
| V | `CoutStockInitial` (gel, correction) | `cout_stock_initial` | — | Oui pour la correction | Journal dédié | Inchangé (valorisation seulement) |

**Chemins indirects :**
- `stock_disponible` et `stock_initial` restent dans `Article::$fillable` : tout appel `update()` ou `create()` peut les écrire ;
- toute requête directe (Query Builder ou SQL) peut le faire aussi ;
- les mouvements sont modifiables et supprimables par Eloquent ou SQL (R-08).

Aucun seeder, import, tâche planifiée, observateur ni événement n'écrit le stock (vérifié).

### 1.3 Calcul et synchronisation

- **Pas de synchronisation** : chaque point d'entrée met à jour la projection lui-même (W3, W4, W5, W7) ou l'écrase (W1, W2).
- Registre lu à la demande : `LectureStock` (inventaire), `Valorisation` et `EtatsStock` (états, CMUP). L'inventaire inclut tous les mouvements ; les états ne retiennent que les mouvements datés jusqu'à la date de fin.
- Le CMUP est rejoué à chaque appel, par date puis par identifiant. Les ajustements signés suivent les règles validées : manque traité comme une sortie, surplus au CMUP courant, coût inconnu conservé inconnu.

### 1.4 Transactions et verrous

| Opération | Ordre de verrouillage | Tentatives |
|---|---|---|
| Livraison | Demande, lignes, articles (identifiant croissant) | 3 |
| Réception | Commande, lignes, articles (identifiant croissant) | 1 |
| Rebut | Article | 3 |
| Saisie et validation d'inventaire | Inventaire, lignes, articles (identifiant croissant) | 3 |
| **Paramétrage (W2)** | **Aucun** | — |
| Création d'article (W1) | Aucun (article nouveau) | — |

Les articles sont toujours verrouillés en dernier et dans le même ordre, donc aucun cycle d'interblocage n'existe entre les opérations du registre. **Le paramétrage est hors de ce schéma** : il peut écraser une valeur pendant qu'une livraison la modifie (mise à jour perdue).

### 1.5 Relations entre mouvements, articles et opérations

| Lien | Mécanisme | Protection |
|---|---|---|
| Mouvement → article | `mouvement_stocks.article_id`, clé étrangère **`ON DELETE CASCADE`** | **Aucune** : la suppression d'un article efface ses mouvements, sauf s'il a des lignes d'inventaire (`inventaire_lignes.article_id` en `RESTRICT`) |
| Article → catégorie, type | `ON DELETE CASCADE` | Aucune en base (archivage logique dans l'application) |
| Mouvement → opération | `source_type` (`DEMANDE`, `COMMANDE`, `INVENTAIRE`, `MISE_AU_REBUT`), `source_id`, `reference_source` | Contrôle applicatif d'existence ; déclencheur `mouvements_origine_immuable` |
| Ajustement → ligne d'inventaire | `inventaire_ligne_id` | **Unique en base** (un ajustement par ligne) |
| Demande avec sorties | Déclencheur `demandes_interdire_suppression_si_mouvements` | Suppression refusée |

### 1.6 Protections existantes contre les modifications directes

| Protection | Niveau | Couvre |
|---|---|---|
| Garde `Article::saving` | Application | Stock initial négatif ; coût figé ; `parametre_le` |
| Garde `MouvementStock::saving` et `updating` | Application | Origine valide et immuable ; `sens` réservé aux ajustements |
| Déclencheur `mouvements_origine_immuable` | Base | Origine d'un mouvement |
| Déclencheur `demandes_interdire_suppression_si_mouvements` | Base | Suppression d'une demande ayant des sorties |
| Unicité `inventaire_ligne_id`, `article_engage` | Base | Double ajustement ; double engagement d'un article |
| Contrôles de l'inventaire | Application | Validation bloquée si la projection ou le registre ont changé hors mouvement depuis le comptage |
| **Absentes** | — | Écriture de `stock_disponible` ; modification de la quantité, de la date, du type, du prix ou du sens d'un mouvement ; suppression d'un mouvement ; cascades de suppression |

---

## 2. Problèmes confirmés

Reproductions du 16-12-2026, numérotées comme dans le banc H1.

| # | Gravité | Problème | Preuve | Statut |
|---|---|---|---|---|
| **P-01** | Critique | **C-01a** : le paramétrage écrit `stock_disponible` librement (15 → 999, puis −7), sans mouvement ni journal | R-02a, R-02b | Ouvert |
| **P-02** | Critique | **C-01b** : `stock_initial` modifiable après des mouvements (10 → 50), ce qui réécrit les états passés (stock de fin de janvier 15 → 55) ; la projection n'est pas suivie | R-03 | Ouvert |
| **P-03** | Élevée | La création d'un article accepte `stock_disponible` (projection 40, registre 0) | R-01 | Ouvert |
| **P-04** | Élevée | Le paramétrage n'a ni verrou ni transaction : mise à jour perdue en concurrence avec une livraison ou une réception | Lecture du code (W2) | Ouvert |
| **P-05** | Critique (cause des autres) | Aucune garde sur le modèle : `Article::update(['stock_disponible' => …])` accepté ; mouvement modifié (quantité, date) et supprimé par Eloquent | R-08, R-08b | Ouvert |
| **P-06** | Élevée | Les contrôles de disponibilité (livraison, rebut, quantités accordées) portent sur la projection : une projection gonflée autorise une sortie sans stock réel (registre −28) | R-07 | Ouvert (décision P-D3) |
| **P-07** | Moyenne | Paramétrage avec champs vides : erreur SQL 500 | R-04 | Ouvert |
| **P-08** | Moyenne | La régularisation d'un stock initial négatif modifie le registre, mais pas la projection (registre 10, projection 6) | R-09 | Ouvert (par conception ; décision P-D5) |
| **P-09** | Moyenne | Suppression d'un article (ou d'une catégorie, ou d'un type) = suppression en cascade de ses mouvements (sauf articles déjà inventoriés) | Schéma | Ouvert |
| **P-10** | Critique, hors H2 | Dates libres (réception passée, future ou antérieure à la commande ; rebut futur ou antidaté), donc CMUP rétroactif (100 → 200) | R-05, R-06 | Ouvert : **lot H3** (D-02) ; seul le plancher du comptage est en place |
| — | Info | Correction du coût du stock initial : valorisation passée modifiée (800 → 2 000) | R-10 | Conforme à R-03 (exceptionnel, journalisé) |

**Résolus depuis H1 :**
- rebut non atomique (AC-05) ;
- ordre de verrouillage de la réception (AC-10) ;
- ajustements sans sens (traités par le sens et l'état dédié) ;
- absence de procédure de correction des écarts (inventaire et réalignement).

---

## 3. Risques techniques et métier

| Risque | Nature | Conséquence |
|---|---|---|
| Stock opérationnel faux | Métier | Livraisons refusées à tort ou acceptées sans stock ; ruptures et alertes erronées |
| Écarts invisibles | Métier, audit | Une écriture directe ne laisse aucune trace : impossible de savoir qui a modifié le stock, quand et pourquoi |
| Historique réécrit | Comptable | La modification du stock initial (et les dates libres, H3) change les états de périodes déjà closes et le CMUP |
| Mise à jour perdue | Technique | Le paramétrage efface le résultat d'une livraison concurrente |
| Contournement du futur service | Technique | Tant que le modèle accepte l'écriture, tout nouveau code peut réintroduire un écart |
| Perte du registre | Technique | Suppression en cascade des mouvements avec un article |
| Réalignement massif | Métier | Un réalignement automatique masquerait des pertes ou des erreurs réelles. **Écarté**, conformément à la consigne |
| Écarts historiques bloquants | Métier | Avec un contrôle sur le registre, des écarts anciens pourraient bloquer des livraisons légitimes (décision P-D3) |

---

## 4. Écarts potentiels entre registre et projection

### 4.1 Sources d'écart

| Source | Sens de l'écart | Encore possible ? |
|---|---|---|
| Paramétrage (W2) écrasant `stock_disponible` | Quelconque | **Oui** (P-01) |
| Création avec `stock_disponible` (W1) | Projection > registre | **Oui** (P-03) |
| Stock initial modifié après des mouvements (W2) | Registre déplacé | **Oui** (P-02) |
| Régularisation d'un stock initial négatif (W6) | Registre augmenté | **Oui** (P-08) |
| Écriture SQL ou Eloquent directe | Quelconque | **Oui** (P-05) |
| Anciennes règles : P1-04, livraisons d'avant les mouvements, livraisons partielles, rebut non atomique | Historique | Non (corrigées), mais **déjà présentes** dans les données |
| Réalignement d'inventaire | Résorbe l'écart | Volontaire et tracé |

### 4.2 Mesure

Les requêtes de H1 (annexe A de `RAPPORT_H1_DIAGNOSTIC_STOCK.md`) restent valables. Le calcul du registre doit désormais **inclure les ajustements signés** : l'annexe A du présent rapport donne les versions mises à jour (Q01, Q02, Q03) et une requête Q17 qui recense les ajustements d'inventaire et les réalignements. Elles sont à exécuter **sur une copie récente de production, avec un compte en lecture seule**.

### 4.3 Conservation des écarts historiques (stratégie proposée)

1. **Aucun réalignement automatique**, ni par une migration, ni par un traitement, ni à la première utilisation.
2. **Invariant différentiel** : à partir de H2, toute opération du registre fait varier le registre et la projection **du même montant**. Un écart existant reste donc **constant** : il ne croît pas, ne disparaît pas et reste mesurable.
3. **Résorption uniquement par l'inventaire** : un inventaire, général de reprise ou partiel ciblé, avec réalignement demandé (motif), validé par une personne distincte et journalisé.
4. **Suivi** : la commande de diagnostic (H2a) liste les articles en écart. Leur nombre doit seulement décroître, au fil des inventaires.

---

## 5. Recommandations d'architecture

### 5.1 Registre fiable et service unique `RegistreStock`

**`App\Stock\RegistreStock`**, seul point d'écriture de `stock_disponible` et du registre. Il expose une méthode par opération :

| Méthode | Remplace | Mouvement | Projection |
|---|---|---|---|
| `receptionner(...)` | Écritures de W5 | `ENTREE` | +q |
| `livrer(...)` | Écritures de W4 | `SORTIE` | −q (conditionnel) |
| `rebuter(...)` | Écritures de W3 | `REBUT` | −q (conditionnel) |
| `ajusterInventaire(...)` | Écritures de W7 | `AJUSTEMENT` ± | ± écart, ou réalignement demandé |
| `definirStockInitial(...)` | Stock initial de W2 | Aucun | Voir § 5.3 |
| `regulariserStockInitialNegatif(...)` | W6 | Aucun | Selon P-D5 |

Chaque méthode, dans **une** transaction :
1. verrouille les articles par identifiant croissant ;
2. contrôle les quantités sur la valeur verrouillée, et le plancher (dates en H3) ;
3. crée le mouvement ;
4. met à jour la projection de façon conditionnelle (`WHERE stock_disponible = …` ou `>= q`), en vérifiant qu'une ligne et une seule a été modifiée ;
5. journalise.

Les règles métier des contrôleurs (anti-rejeu, quantités accordées, reste à recevoir, jeton) restent où elles sont : seule l'écriture du stock est centralisée.

### 5.2 Projection `stock_disponible` protégée

1. Retirer `stock_disponible` et `stock_initial` de `Article::$fillable`.
2. Garde `Article::saving` : refuser toute modification de `stock_disponible` hors d'un indicateur « registre en cours » (`RegistreStock::enCours()`), sur le modèle de `RegularisationStockInitial::enCours()`.
3. Les écritures par requête directe (`increment`, `decrement`, `update`) n'existent plus que dans `RegistreStock`. Un **test statique** vérifie qu'aucun autre fichier de `app/` n'écrit `stock_disponible`.
4. **Option en base** (décision P-D2) : un déclencheur `BEFORE UPDATE` sur `articles` refuse un changement de `stock_disponible` si la variable de session `@gestok_registre` n'est pas positionnée par `RegistreStock`. C'est robuste contre les écritures SQL directes, mais cela demande le privilège `TRIGGER` et une discipline d'usage.

### 5.3 Stock initial

- **Modifiable seulement avant le premier mouvement**, et seulement si la projection est égale à l'ancien stock initial (article cohérent). La projection suit alors la nouvelle valeur, dans la même écriture.
- Si la projection diffère déjà (écart historique sans mouvement), la modification est **refusée** et renvoyée vers un inventaire : pas de réalignement implicite.
- **Après le premier mouvement : verrouillé.** La correction passe par l'inventaire (ajustement), jamais par la fiche.
- Régularisation d'un stock initial négatif : conservée, par `RegistreStock`. Son effet sur la projection est soumis à la décision P-D5.

### 5.4 Opérations atomiques et traçables

Elles sont déjà en place pour W3, W4, W5 et W7. H2 les **centralise** sans en changer le comportement, et ajoute :
- le verrou et la transaction au paramétrage (sans écriture du stock) ;
- la validation des champs vides, qui supprime l'erreur 500 (P-07).

### 5.5 Procédure de régularisation exceptionnelle

- **Recommandation : l'inventaire partiel ciblé est la procédure exceptionnelle.** Il porte sur un seul article si besoin, avec comptage, motif, réalignement éventuel et validation par une personne distincte, le tout journalisé. Aucun nouveau circuit n'est à créer, et l'auto-validation est impossible.
- *Alternative, déconseillée* : une « régularisation exceptionnelle de projection » directe, sous permission dédiée, avec motif et journal, mais sans comptage ni second validateur. Elle serait plus rapide, mais affaiblirait le contrôle.

### 5.6 Contrôle des sorties

La projection reste la référence opérationnelle des contrôles. Le contrôle sur le registre peut s'y **ajouter** (registre après sortie ≥ 0) : c'est la décision P-D3. Avec des écarts historiques, ce contrôle supplémentaire pourrait bloquer des livraisons tant que l'inventaire de reprise n'est pas fait. Recommandation : l'activer après la reprise.

---

## 6. Modifications nécessaires, par priorité

| Priorité | Modification | Problèmes |
|---|---|---|
| **P0** | Commande de diagnostic en lecture seule `gestok:stock:diagnostic-coherence` (écarts, stocks négatifs, mouvements sans date ou futurs), sortie CSV | Mesure préalable (§ 4) |
| **P0** | Paramétrage : `stock_disponible` ignoré côté serveur et affiché en lecture seule ; `stock_initial` refusé dès qu'un mouvement existe ; verrou et transaction ; validation des champs | P-01, P-02, P-04, P-07 |
| **P0** | Création d'article : `stock_disponible` ignoré (0, cohérent avec un stock initial à 0) | P-03 |
| **P1** | Service `RegistreStock` ; W3, W4, W5 et W7 y passent sans changement de comportement | P-05 (préparation) |
| **P1** | Garde du modèle `Article` et retrait du `$fillable` ; test statique | P-05 |
| **P1** | Garde du modèle `MouvementStock` : modification de la quantité, de la date, du type, du sens, de l'article ou du prix refusée ; suppression refusée | P-05 |
| **P2** | Déclencheurs en base sur `mouvement_stocks` (modification et suppression) | P-05 (défense en profondeur) |
| **P2** | Cascades `ON DELETE CASCADE` vers les mouvements remplacées par `RESTRICT` | P-09 |
| **P2** | Régularisation du stock initial négatif par `RegistreStock` | P-08 |
| **P3** | Déclencheur de protection de `stock_disponible` (variable de session) | Option P-D2 |
| **P3** | Contrôle complémentaire sur le registre pour les sorties | P-06, après la reprise |
| Hors H2 | Dates (D-02) | P-10 : lot H3 |

---

## 7. Migrations éventuellement nécessaires

**Aucune migration n'est indispensable aux priorités P0 et P1** : elles portent sur le code. Pour les suivantes, chaque migration serait créée, documentée, testée sur une base de test, et **jamais exécutée sur une base réelle sans votre accord** :

| # | Migration | Prérequis | Risque |
|---|---|---|---|
| M-1 | Déclencheurs `mouvement_stocks` : refus de `UPDATE` sur la quantité, la date, le type, le sens, l'article, le prix et `inventaire_ligne_id`, et refus de `DELETE` | Privilège `TRIGGER` (comme `ProtectionsBase`) ; tolérance si absent | Bloque toute correction SQL manuelle : voulu |
| M-2 | Clés étrangères vers les mouvements et les articles en `RESTRICT` (`mouvement_stocks.article_id`, `articles.categorie_id`, `articles.type_article_id`) | Q14 et contrôle d'absence d'orphelins sur la copie | Une suppression physique échouera au lieu d'effacer : voulu |
| M-3 | Déclencheur `articles.stock_disponible` conditionné à `@gestok_registre` | Décision P-D2 | Toute écriture directe refusée, y compris un correctif d'urgence |
| M-4 | Journal du paramétrage des articles (`historique_articles` : prix, seuil, stock initial avant le premier mouvement, archivage) | A-28 de la feuille de route | Additive |
| M-5 | `date_mouvement` obligatoire | Q09 « sans date » = 0 sur la copie | **Reporté à H3** |

Aucune migration ne modifie de données existantes, et aucune ne réaligne de stock.

---

## 8. Tests à prévoir

| Thème | Tests |
|---|---|
| **C-01** | Le paramétrage n'écrit jamais `stock_disponible` (valeur envoyée ignorée ou refusée) ; stock initial modifiable avant le premier mouvement (projection suivie si l'article est cohérent), refusé si l'article est incohérent, refusé après le premier mouvement ; création sans `stock_disponible` ; champs vides sans erreur 500 |
| **Garde des modèles** | `Article::update(['stock_disponible' => …])` refusé hors registre ; modification et suppression d'un mouvement refusées ; test statique (aucune écriture de `stock_disponible` hors de `RegistreStock`) |
| **Non-régression** | Livraison : quantités accordées, livraison intégrale, quantités nulles livrées sans mouvement, anti-rejeu. Réception : jeton, reste à recevoir. Rebut. Validation d'inventaire et réalignement. Tous les tests existants (1 072) |
| **Invariant différentiel** | Pour chaque opération, la variation du registre est égale à celle de la projection ; un écart historique reste constant après livraison, réception, rebut et ajustement |
| **Concurrence** | Paramétrage contre livraison : plus de mise à jour perdue. Double livraison et double validation à deux connexions (comme `LivraisonConcurrenceTest`) |
| **Protections en base** (si M-1 à M-3) | Refus d'un `UPDATE` ou d'un `DELETE` direct ; présence des déclencheurs (`gestok:verifier-protections-base`) ; tolérance sans privilège |
| **Diagnostic** | La commande restitue un jeu d'anomalies connu, en lecture seule (aucune écriture) |
| **États et CMUP** | Résultats inchangés pour toutes les périodes : aucune règle de calcul n'est modifiée |

---

## 9. Plan d'implémentation progressif

Chaque étape fait l'objet d'un rapport, d'une revue et de votre validation avant la suivante.

| Étape | Contenu | Livrable de validation |
|---|---|---|
| **H2a : mesure** | Commande `gestok:stock:diagnostic-coherence` (lecture seule) ; exécution par vous sur une copie récente, en lecture seule | Nombre et liste des écarts, pour arbitrer les étapes suivantes |
| **H2b : C-01** | Paramétrage et création sans écriture de `stock_disponible` ; stock initial verrouillé après le premier mouvement ; verrou et validation | Tests C-01 ; pas de changement pour les autres opérations |
| **H2c : registre central** | `RegistreStock` ; W3, W4, W5 et W7 y passent à comportement identique | Suite complète identique ; tests d'invariant différentiel |
| **H2d : gardes** | Gardes des modèles `Article` et `MouvementStock` ; test statique | Plus aucune voie d'écriture hors registre dans le code |
| **H2e : protections en base** (sur décision) | M-1, M-2 (M-3 en option) | Tests de refus ; vérification des déclencheurs |
| **H2f : reprise** | Procédure documentée de l'inventaire général de reprise (exécuté par l'exploitation, sur décision) ; suivi du nombre d'écarts | Écarts résorbés par des réalignements tracés |
| H3 (ensuite) | Dates D-02 | — |

---

## 10. Points de décision avant l'implémentation

| # | Question | Recommandation |
|---|---|---|
| **P-D1** | Exécution des requêtes de l'annexe A et de la commande H2a sur une copie récente de production : qui, quand, avec quel compte en lecture seule ? | Avant H2b |
| **P-D2** | Protection de `stock_disponible` en base par un déclencheur conditionné à une variable de session (M-3) ? | Non dans un premier temps : garde applicative et test statique d'abord ; à réexaminer après H2d |
| **P-D3** | Contrôle complémentaire sur le registre pour les sorties ? | Oui, mais après l'inventaire de reprise |
| **P-D4** | Procédure de régularisation exceptionnelle : inventaire partiel ciblé (recommandé) ou circuit direct dédié ? | Inventaire partiel ciblé |
| **P-D5** | Régularisation d'un stock initial négatif : la projection doit-elle suivre ? | Non (invariant différentiel) ; écart résorbé par l'inventaire |
| **P-D6** | Paramétrage : une valeur `stock_disponible` envoyée doit-elle être ignorée en silence ou refusée avec un message ? | Ignorée côté serveur (champ en lecture seule) ; refus si la valeur envoyée diffère de la valeur actuelle, pour signaler une tentative |
| **P-D7** | Stock initial d'un article sans mouvement mais déjà incohérent (projection ≠ stock initial) | Modification refusée ; passer par un inventaire |
| **P-D8** | Cascades de suppression en `RESTRICT` (M-2) | Oui, après le contrôle Q14 |

---

## Annexe A : requêtes de mesure mises à jour (lecture seule)

Les requêtes de l'annexe A de H1 restent valables. Remplacer **Q01, Q02 et Q03** par les versions ci-dessous, qui incluent les ajustements signés, et ajouter **Q17**. À exécuter sur une copie récente de production, avec un compte `SELECT` seulement, dans une transaction en lecture seule terminée par `ROLLBACK`.

```sql
SET SESSION TRANSACTION READ ONLY;
START TRANSACTION READ ONLY;

-- Variation signée d'un mouvement (anciens AJUSTEMENT sans sens : 0, comme dans les états)
-- CASE WHEN type='ENTREE' THEN quantite WHEN type IN ('SORTIE','REBUT') THEN -quantite
--      WHEN type='AJUSTEMENT' AND sens='+' THEN quantite WHEN type='AJUSTEMENT' AND sens='-' THEN -quantite ELSE 0 END

-- Q01 Écart projection / registre, par article
SELECT a.id, a.code, a.libelle, a.archiver, a.stock_initial, a.stock_disponible,
       a.stock_initial + COALESCE(m.variation,0) AS stock_registre,
       a.stock_disponible - (a.stock_initial + COALESCE(m.variation,0)) AS ecart,
       COALESCE(m.ajustements_sans_sens,0) AS ajustements_sans_sens
FROM articles a
LEFT JOIN (SELECT article_id,
                  SUM(CASE WHEN type='ENTREE' THEN quantite WHEN type IN ('SORTIE','REBUT') THEN -quantite
                           WHEN type='AJUSTEMENT' AND sens='+' THEN quantite WHEN type='AJUSTEMENT' AND sens='-' THEN -quantite ELSE 0 END) AS variation,
                  SUM(type='AJUSTEMENT' AND sens IS NULL) AS ajustements_sans_sens
           FROM mouvement_stocks GROUP BY article_id) m ON m.article_id = a.id
WHERE a.stock_disponible <> a.stock_initial + COALESCE(m.variation,0)
ORDER BY ABS(a.stock_disponible - (a.stock_initial + COALESCE(m.variation,0))) DESC, a.id;

-- Q02 Synthèse
SELECT COUNT(*) AS articles, SUM(ecart <> 0) AS en_ecart, SUM(ecart > 0) AS projection_superieure, SUM(ecart < 0) AS projection_inferieure,
       SUM(stock_disponible < 0) AS projection_negative, SUM(registre < 0) AS registre_negatif, SUM(stock_initial < 0) AS stock_initial_negatif
FROM (SELECT a.stock_initial, a.stock_disponible,
             a.stock_initial + COALESCE(SUM(CASE WHEN m.type='ENTREE' THEN m.quantite WHEN m.type IN ('SORTIE','REBUT') THEN -m.quantite
                 WHEN m.type='AJUSTEMENT' AND m.sens='+' THEN m.quantite WHEN m.type='AJUSTEMENT' AND m.sens='-' THEN -m.quantite ELSE 0 END),0) AS registre,
             a.stock_disponible - (a.stock_initial + COALESCE(SUM(CASE WHEN m.type='ENTREE' THEN m.quantite WHEN m.type IN ('SORTIE','REBUT') THEN -m.quantite
                 WHEN m.type='AJUSTEMENT' AND m.sens='+' THEN m.quantite WHEN m.type='AJUSTEMENT' AND m.sens='-' THEN -m.quantite ELSE 0 END),0)) AS ecart
      FROM articles a LEFT JOIN mouvement_stocks m ON m.article_id = a.id GROUP BY a.id, a.stock_initial, a.stock_disponible) t;

-- Q03 Registre devenu négatif à un moment (ordre de la valorisation)
SELECT article_id, MIN(date_mouvement) AS premiere_date_negative, MIN(cumul) AS minimum_atteint
FROM (SELECT m.article_id, m.date_mouvement,
             a.stock_initial + SUM(CASE WHEN m.type='ENTREE' THEN m.quantite WHEN m.type IN ('SORTIE','REBUT') THEN -m.quantite
                 WHEN m.type='AJUSTEMENT' AND m.sens='+' THEN m.quantite WHEN m.type='AJUSTEMENT' AND m.sens='-' THEN -m.quantite ELSE 0 END)
                 OVER (PARTITION BY m.article_id ORDER BY m.date_mouvement, m.id) AS cumul
      FROM mouvement_stocks m JOIN articles a ON a.id = m.article_id WHERE m.date_mouvement IS NOT NULL) t
WHERE cumul < 0 GROUP BY article_id ORDER BY article_id;

-- Q17 Ajustements d'inventaire et réalignements déjà effectués
SELECT i.reference, i.statut, i.valide_le,
       SUM(l.mouvement_id IS NOT NULL) AS ajustements, SUM(l.projection_apres_regularisation IS NOT NULL) AS realignements,
       SUM(l.statut_comptage = 'NON_COMPTE') AS non_comptees
FROM inventaires i JOIN inventaire_lignes l ON l.inventaire_id = i.id
GROUP BY i.id, i.reference, i.statut, i.valide_le ORDER BY i.id;

ROLLBACK;
```

Les quatre requêtes (Q01, Q02, Q03, Q17) ont été exécutées sans erreur sur la base de test (MariaDB 10.11, transaction en lecture seule, base vide). Q03 utilise des fonctions de fenêtre (MySQL 8 ou MariaDB 10.2 et suivants).

---

## Annexe B : garanties de cette mission

- **Fichiers créés :** 1, ce rapport. Aucun fichier de code, aucune migration, aucune configuration modifiés.
- **Bases de données :** lecture seule de `gestok_test` ; banc d'essai sur la base de test isolée ; aucune connexion à la production, aucune donnée réelle lue ni modifiée.
- **Aucun traitement correctif**, aucun commit, aucun push.

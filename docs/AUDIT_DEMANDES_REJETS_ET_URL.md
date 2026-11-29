# GESTOK : audit des demandes face au stock, des rejets et des identifiants dans les URL

**Date :** 29/11/2026

**Branche :** `feature/consultant-regles-acces`, HEAD `97c9a56` (lecture seule)

**Nature :** analyse uniquement.
- Aucun code, aucune base ni aucune donnée modifiés ; aucune migration.
- Aucun accès à la production.
- Seul ce rapport a été créé.

Les références de lignes sont celles du commit `97c9a56`.

---

## 1. Synthèse exécutive

| Sujet | Constat principal | Gravité |
|---|---|---|
| **1. Stock et demandes** | La règle attendue **n'est pas respectée** : le stock disponible bloque le demandeur à trois endroits (ajout d'un article, modification d'une ligne, liste des articles proposés). La **livraison est déjà conforme** à la règle attendue | **Écart fonctionnel majeur**, correction simple et localisée |
| **2. Rejets** | Le circuit est sûr : personne ne rejette sa propre demande, un rejet n'est possible qu'à l'étape en cours, et une demande livrée ne revient jamais en arrière. En revanche : **aucun historique des rejets**, motif obligatoire seulement dans le navigateur, auteur et date du rejet non enregistrés, motif mal attribué ou périmé à l'affichage, quantités accordées conservées après un rejet final | Sécurité correcte ; **traçabilité insuffisante** |
| **3. Identifiants dans les URL** | **66 routes métier** exposent un identifiant numérique, dans 14 modules. Aucune n'utilise la liaison automatique de Laravel : environ 73 `findOrFail($id)` manuels. L'identifiant de la demande sert aussi de **numéro métier** (« Livraison demande N° … ») | Pas un défaut de sécurité, puisque les autorisations serveur protègent chaque ressource. Chantier transverse à planifier |

**Recommandation générale :**
- traiter le **sujet 1 en priorité**, après confirmation de la règle ;
- renforcer ensuite la **traçabilité des rejets** ;
- ne lancer le **masquage des identifiants** qu'après une décision sur le « numéro public » des demandes. Il doit rester une mesure de confort et de discrétion, **jamais une protection d'accès**.

---

## 2. État actuel du contrôle du stock (sujet 1)

### 2.1 Contrôles recensés, étape par étape

| Étape | Code | Contrôle de stock | Bloquant pour le demandeur | Message |
|---|---|---|---|---|
| Création de la demande (en-tête) | `DemandeController::store` (l. 329) ; vue `demandes/create` alimentée par `create()` (`Article::where('archiver', 0)`) | Aucun | Non | — |
| **Liste des articles proposés** (ajout et modification d'une ligne) | `DemandeController::show` (l. 432), filtre `->where('stock_disponible', '>', 0)` à la **l. 438**, plus `prix_unitaire` et `stock_securite` non nuls | **Les articles à stock nul sont absents de la liste** | **Oui** : impossible de demander un article épuisé | Aucun (l'article n'apparaît simplement pas) |
| **Ajout d'un article** | `ArticleDemandeController::store` (l. 24), contrôle aux **l. 51-52** : `if ($request->quantite > $article->stock_disponible)` | Quantité demandée supérieure au stock disponible | **Oui** | « Stock insuffisant » |
| **Modification d'une ligne** | `ArticleDemandeController::update` (l. 72), contrôle aux **l. 138-152** | Idem | **Oui** | « Stock insuffisant pour cet article. » |
| Suppression d'une ligne | `ArticleDemandeController::destroy` (l. 183) | Aucun | Non | Message trompeur : « Article supprimé et stock mis à jour » (l. 198), alors qu'aucun stock ne bouge |
| Soumission | `DemandeController::soumettre` (l. 1110) : statut « En préparation » et au moins une ligne | Aucun | Non | — |
| Validation du supérieur | `validerSuperieur` (l. 846) | Aucun | Non | — |
| Quantités accordées (gestionnaire) | `valider` (l. 534) : entier positif ou nul (l. 594) | **Aucun côté serveur.** Dans la vue `demandes/show.blade.php` (l. 627-637), la saisie est bornée **dans le navigateur seulement** à `max = min(quantité demandée, stock disponible)`, avec cette valeur proposée par défaut | Non (concerne le gestionnaire) | — |
| Validation finale | `validationFinale` (l. 1033) | Aucun | Non | — |
| **Livraison** | `livrer` (l. 682), contrôle de tous les besoins par article (l. 780-793), puis décrément conditionnel (l. 803-816) | **Oui, conforme à la règle attendue** (§ 2.2) | Non (gestionnaire) | « Stock insuffisant pour {article} » |

### 2.2 La livraison respecte déjà la règle attendue

Vérification dans `DemandeController::livrer` :

| Règle attendue | Implémentation |
|---|---|
| Livraison intégrale des quantités positives accordées si le stock suffit | Quantité livrée = `quantite_accordee ?? quantite` (l. 742) ; une sortie par ligne |
| Refus de toute la livraison si une quantité positive ne peut pas être satisfaite | Contrôle de **tous** les besoins, cumulés par article, **avant** la moindre écriture (l. 780-793) ; transaction unique |
| Aucun mouvement ni changement de stock en cas de refus | Retour avant écriture ; décrément conditionnel `where('stock_disponible', '>=', …)` et exception qui annule tout (l. 803-816) |
| Quantités accordées nulles ignorées | `if ($quantiteLivree > 0)` (l. 746) |
| Demande à quantités toutes nulles livrable si elle a des lignes | Aucun besoin, passage direct à l'état « livrée » ; refus seulement si aucune ligne (l. 728) |

**Tests existants qui le démontrent** (`tests/Feature/L14/LivraisonDemandeTest.php`) :
- `test_ligne_accordee_a_zero_ignoree_sans_sortie` ;
- `test_toutes_les_quantites_accordees_nulles_livree_sans_mouvement` ;
- `test_stock_insuffisant_sur_un_seul_article_refus_global` ;
- `test_stock_devenu_insuffisant_depuis_l_accord_refus_sans_livraison_partielle` ;
- `test_deux_lignes_du_meme_article_total_insuffisant_refus_global` ;
- `test_relance_apres_reapprovisionnement_une_seule_sortie_par_ligne`.

**Concurrence :** `LivraisonConcurrenceTest`.

### 2.3 Conséquences sur les quantités

| Quantité | Effet actuel du stock |
|---|---|
| **Demandée** | Plafonnée par le stock disponible **au moment de la saisie** : le demandeur ne peut pas exprimer son besoin réel quand le stock est insuffisant |
| **Accordée** | Proposée par défaut à `min(demandée, stock)` et bornée dans le navigateur. Le gestionnaire ne peut donc pas, depuis l'écran, accorder plus que le stock du moment. Le serveur n'impose **aucune** limite, même pas « accordée ≤ demandée » |
| **Livrée** | Égale à l'accordée (ou à la demandée sans accord). Refus global si le stock est insuffisant **au moment de la livraison** |

---

## 3. Écarts par rapport à la règle attendue (sujet 1)

| N° | Écart | Fichier et ligne | Effet |
|---|---|---|---|
| **S1** | L'ajout d'un article est refusé si la quantité dépasse le stock | `ArticleDemandeController::store`, l. 51-52 | Bloque le demandeur |
| **S2** | La modification d'une ligne est refusée si la quantité dépasse le stock | `ArticleDemandeController::update`, l. 138-152 | Bloque le demandeur |
| **S3** | Les articles à stock nul ne sont pas proposés | `DemandeController::show`, l. 438 | Bloque le demandeur. **Effet de bord :** dans la fenêtre de modification d'une ligne (`demandes/show.blade.php`, environ l. 503-513), si l'article de la ligne est tombé à zéro, il n'est plus dans la liste ; le premier article est présélectionné, et enregistrer la quantité **changerait l'article à l'insu du demandeur** |
| S4 | La saisie des quantités accordées est bornée par le stock, dans le navigateur seulement | `demandes/show.blade.php`, l. 636-637 | Contrôle de stock anticipé au niveau du gestionnaire. À confirmer métier (§ 11) |
| S5 | Messages trompeurs « … et stock mis à jour » à l'ajout et à la suppression d'une ligne | `ArticleDemandeController`, l. 63 et 198 | Information inexacte (aucun mouvement de stock) |

**Ce qui est déjà conforme :** création, soumission, validations du supérieur et finale (aucun contrôle de stock), et livraison (§ 2.2).

---

## 4. Analyse complète des rejets (sujet 2)

### 4.1 Les trois rejets

| Critère | Rejet du supérieur | Rejet du gestionnaire | Rejet final |
|---|---|---|---|
| Méthode et route | `DemandeController::rejeterSuperieur` (l. 879), `PUT demandes/{id}/rejeter-superieur` | `rejeterGestionnaire` (l. 486), `PUT demandes/{id}/rejeter-gestionnaire` | `rejeterFinale` (l. 998), `PUT demandes/{id}/rejet-finale` |
| 1. Statut autorisé avant | « En attente supérieur » (`abort_unless`, 403 sinon) | « En attente gestionnaire » | « En attente validation finale », sans validation finale ni livraison |
| 2. Rôles et permissions | Supérieur hiérarchique du demandeur (titulaire, second titulaire) ou intérimaire de son entité | Capacité `traiter-demandes` : Gestionnaire, SuperAdmin (`Capacites.php`, l. 115) | Capacité `valider-finale-demandes` : ValidateurDemande ou permission `valider-demande` (l. 117) |
| 3. Contrôle serveur | `authorize('deciderSuperieur')` : jamais propriétaire, et `User::peutValiderCommeSuperieur` (l. 267). Verrou `lockForUpdate` | `authorize('deciderGestionnaire')` : jamais propriétaire. Verrou | `authorize('deciderFinale')` : jamais propriétaire. Verrou |
| 4. Statut après | « En préparation » | « En préparation » | « En préparation » |
| 5. Quantités demandées | Inchangées ; de nouveau modifiables par le demandeur | Inchangées ; modifiables | Inchangées ; modifiables |
| 5. Quantités accordées | Non concernées (pas encore saisies) | Non concernées normalement : le rejet n'est possible qu'avant la saisie | **Conservées** sur les lignes (aucune remise à zéro de `article_demande.quantite_accordee`) |
| 6. Validations précédentes | `validation_superieur` remis à 0 | Les trois indicateurs remis à 0 | Les trois indicateurs remis à 0 |
| 6. Dates et auteurs des validations précédentes | Inchangés | `gestionnaire_id` et `date_validation_gestionnaire` **conservés** malgré l'indicateur à 0 | `gestionnaire_id`, `validateur_final_id` et leurs dates **conservés** |
| 7. Motif | `commentaire_superieur` ← `commentaire` | `commentaire_gestionnaire` ← `commentaire` | `commentaire_validation_finale` ← `motif_rejet` |
| 7. Motif obligatoire ? | **Navigateur seulement** (`required` dans `indexSuperieur.blade.php`, l. 241) ; aucune validation serveur | **Navigateur seulement** (`gestionnaire.blade.php`, l. 429 ; `index.blade.php`, l. 330) | **Navigateur seulement** (`validationFinale/index.blade.php`, l. 269) |
| 8. Auteur du rejet enregistré ? | **Non** (`superieur_id` n'est écrit qu'à la validation) | **Non** | **Non** |
| 8. Date du rejet enregistrée ? | **Non** (seulement `updated_at`) | **Non** | **Non** |
| 9. Historique | **Aucun** : un seul champ par niveau, écrasé au rejet suivant | Idem | Idem |
| 10. Correction et nouvelle soumission | Lignes et en-tête modifiables (`validation_superieur` = 0), puis `soumettre` (l. 1110) vers « En attente supérieur » | Idem | Idem |

### 4.2 Vérifications demandées

| Point | Résultat | Preuve |
|---|---|---|
| Personne ne rejette sa propre demande | ✅ Implémenté | `DemandePolicy::deciderSuperieur`, `deciderGestionnaire` et `deciderFinale` (`! estProprietaire`) ; `User::peutValiderCommeSuperieur`, l. 269 ; test `CircuitDemandesTest::test_personne_ne_valide_ni_ne_rejette_sa_propre_demande` |
| Un rejet ne contourne pas les validations obligatoires | ✅ Il ramène toujours à « En préparation » et remet les indicateurs à 0 : il faut repasser par les trois niveaux | Test `test_un_rejet_renvoie_en_preparation_puis_la_demande_est_resoumise` |
| Une demande livrée ou clôturée ne revient pas en arrière | ✅ Les rejets exigent un statut antérieur ; la validation finale est irréversible ; la livraison est verrouillée | Test `CircuitDemandesTest`, l. 225-227 (« Une demande livrée ne peut pas être rouverte ») ; tous les rejets en `abort_unless` sur le statut |
| Historique des rejets et des nouvelles soumissions | ❌ **Absent** : ni table, ni journal. Chaque rejet écrase le motif du même niveau. La livraison **efface** les trois motifs (l. 834-836). La resaisie du gestionnaire efface le motif final (l. 628 et 652) | Aucune table `historique_demandes` (modèles : seuls `HistoriqueRole`, `HistoriqueSuperieur` et `HistoriqueEntite` existent) |
| Notifications et messages | Aucune notification (ni courriel, ni notification Laravel pour les demandes). Messages flash : « Demande rejetée. » pour les trois rejets, cohérent avec la transition | Recherche `Notification`/`Mail::` : rien pour les demandes |
| **Motif affiché** | ❌ **Incohérences** dans la fiche `demandes/show.blade.php`, l. 84-108 (détail en § 4.3) | — |

### 4.3 Incohérences de l'affichage du motif

| Défaut | Détail |
|---|---|
| Auteur mal libellé | Le motif d'un rejet final est présenté comme venant du « Demandeur » (`$acteur = 'Demandeur'`, l. 89). C'est le valideur final |
| Priorité fixe | Ordre d'affichage : validation finale, puis gestionnaire, puis supérieur, quel que soit le rejet le plus récent. Exemple : rejet final, nouvelle soumission, puis rejet du supérieur. La fiche affiche encore **l'ancien motif final**, attribué au « Demandeur » |
| Motifs périmés | Ils restent affichés après correction et nouvelle soumission, jusqu'à la livraison |

### 4.4 Règles implémentées et règles absentes

| Règle | Statut |
|---|---|
| Rejet seulement à l'étape en cours, par l'acteur habilité, jamais sur sa propre demande | **Implémentée** |
| Retour en préparation, nouvelle soumission par trois niveaux | **Implémentée** |
| Aucun retour arrière après validation finale ou livraison | **Implémentée** |
| Motif obligatoire **côté serveur** | **Absente** (navigateur seulement) |
| Auteur et date de chaque rejet | **Absente** |
| Historique complet des décisions (rejets, nouvelles soumissions, validations) | **Absente** |
| Remise à zéro des quantités accordées après un rejet final | **Absente.** À décider (§ 11) : elles restent sur les lignes. Sans risque si le gestionnaire ressaisit tout, mais une ligne ajoutée après le rejet n'aura pas d'accordée |
| Quantité accordée inférieure ou égale à la quantité demandée, côté serveur | **Absente** (borne du navigateur seulement) |
| Remise à zéro des auteurs et dates des validations annulées | **Absente** (champs conservés malgré les indicateurs à 0) |

---

## 5. Diagramme du circuit des demandes

```
                     ┌──────────────────────┐
     créer (store)   │    En préparation    │◄──────────────────────────────────────────────┐
  ──────────────────►│ lignes modifiables   │◄───────────────────────────┐                  │
                     └─────────┬────────────┘◄────────────┐              │                  │
                   soumettre   │ (propriétaire,           │              │                  │
                               │  au moins une ligne)     │              │                  │
                               ▼                          │ rejet        │ rejet            │ rejet
                     ┌──────────────────────┐             │ supérieur    │ gestionnaire     │ final
                     │  En attente supérieur│─────────────┘              │ (indicateurs     │ (indicateurs
                     │ (lignes encore       │                            │  remis à 0)      │  remis à 0)
                     │  modifiables)        │                            │                  │
                     └─────────┬────────────┘                            │                  │
           validerSuperieur    │                                         │                  │
                               ▼                                         │                  │
                     ┌──────────────────────┐                            │                  │
                     │En attente gestionnaire│───────────────────────────┘                  │
                     └─────────┬────────────┘                                               │
       valider (quantités      │                                                            │
       accordées)              ▼                                                            │
                     ┌──────────────────────────────┐   resaisie possible tant que         │
                     │ En attente validation finale │◄─ la validation finale n'est pas faite│
                     └─────────┬────────────────────┘───────────────────────────────────────┘
          validationFinale     │  (irréversible)
                               ▼
                     ┌──────────────────────┐
                     │ En attente livraison │   livrer : refus global si le stock est
                     └─────────┬────────────┘   insuffisant, aucun mouvement
                     livrer    ▼
                     ┌──────────────────────────────┐
                     │ En attente réception demandeur│
                     └─────────┬────────────────────┘
          confirmerReception   ▼
                     ┌──────────────────────────────┐
                     │  Livrée - Demande clôturée   │  (état final)
                     └──────────────────────────────┘
```

**États lus par le code mais jamais écrits par le circuit actuel :**
- « En attente accord demandeur » (`validerDemandeur`, point Q8) ;
- « Rejetée », « Rejetée gestionnaire », « Rejetée validation finale » (filtres de listes et badges, données anciennes) ;
- « Validée ».

---

## 6. Inventaire des URL exposant des identifiants (sujet 3)

### 6.1 Routes

Source : `php artisan route:list`, en lecture.
- 179 routes au total ;
- 68 avec paramètre, dont **66 identifiants métier** ;
- les 2 autres sont des routes d'authentification à jeton signé (`reset-password/{token}`, `verify-email/{id}/{hash}`), hors sujet.

| Module (ressource) | Routes | Routes concernées |
|---|---|---|
| Demandes (`Demande`) | 14 | `demandes/{demande}` (consultation, modification, archivage), `demandes/{id}/…` (soumettre, valider-superieur, rejeter-superieur, valider, rejeter-gestionnaire, validation-finale, rejet-finale, valider-demandeur, livrer, confirmer-reception) |
| Lignes de demande (`ArticleDemande`) | 2 | `article-demandes/{id}` (PUT), `article-demande/{id}` (DELETE) |
| Commandes (`Commande`) | 7 | `commandes/{commande}` (4), `commandes/{id}/livrer`, `soumettre`, `valider` |
| Lignes de commande (`ArticleCommande`) | 2 | `article-commandes/{id}`, `article-commande/{id}` |
| Articles (`Article`) | 5 | `articles/{article}` (4), `articles/{id}/rebut` |
| Utilisateurs (`User`) | 7 | `users/{user}` (4), `users/{id}/bloquer`, `debloquer`, `reactiver` |
| Agences, départements, services | 5, 6, 5 | Ressources, plus `agences/{id}/designer-siege`, `departements/{id}/services`, `departements/par-agence/{agence}`, `services/par-departement/{departement}` (AJAX) |
| Fournisseurs, catégories, types d'articles | 4, 4, 4 | Ressources |
| Intérims (`InterimValidation`) | 1 | `interims-validation/{id}/revoquer` |

**Identifiants aussi présents dans les paramètres de requête :**
- les filtres des états (`agence_id`, `departement_id`, `article_id`), visibles dans l'adresse des PDF et des retours d'erreur ;
- les valeurs des listes déroulantes de tous les formulaires.

### 6.2 Mécanisme actuel

- **Aucune liaison automatique de modèles** (route model binding) : aucun paramètre typé dans les contrôleurs, aucun `getRouteKeyName`, `Route::bind` ou `resolveRouteBinding`.
- Les ressources (`Route::resource`) nomment le paramètre `{demande}`, `{article}`… mais les méthodes reçoivent `$id` et résolvent à la main : **environ 73 appels** `findOrFail($id)`, `whereKey($id)` ou `find($id)` dans 13 contrôleurs, dont 20 dans `DemandeController` et 8 dans chacun de `CommandeController` et `UserController`.
- **Les autorisations ne dépendent pas de l'identifiant :** chaque action passe par une politique, une capacité ou un contrôle (`peutVoirDemande`, `authorize(...)`, middlewares `can:`). L'identifiant ne protège rien ; un identifiant deviné est refusé par ces contrôles (tests de la matrice d'accès et du circuit).

### 6.3 Usages des identifiants

| Usage | Constat |
|---|---|
| Vues | **105** appels `route(…, $x->id)` : 42 pour les demandes, 11 articles, 8 utilisateurs, 8 commandes, 6 agences, environ 5 par référentiel |
| Identifiants HTML des fenêtres | `#validationModal{{ $demande->id }}`, `#livrer{{ $commande->id }}`, etc. Usage interne, mais visible dans le code de la page |
| JavaScript et AJAX | URL construite `'/departements/' + id + '/services'` (`partials/public/scripts.blade.php`, l. 100) ; un attribut `data-id` ; la visionneuse PDF transporte les filtres par identifiant |
| Formulaires | Champs cachés (`commande_id`, `demande_id`), et valeurs des listes déroulantes des clés étrangères |
| **Données métier** | **Le motif des mouvements de stock contient l'identifiant de la demande :** « Livraison demande N° {id} » (`DemandeController::livrer`, l. 720). Ce motif sert aussi au **contrôle anti-rejeu** de la livraison (l. 721-727). L'identifiant est donc de fait le **numéro public de la demande**, affiché dans les mouvements et les états |
| Exports et PDF | Aucune colonne d'identifiant dans les exports Excel et CSV (`app/Exports`) |
| Base | Toutes les clés étrangères (`user_id`, `demande_id`, `article_id`, `commande_id`, `agence_id`…) et les tables Spatie (`model_id`) portent sur les clés primaires numériques |

**Identifiants métier existants**, tous uniques mais **modifiables** dans les formulaires d'édition :
- colonne `code` : articles, agences, départements, services, fournisseurs, catégories, types d'articles ;
- colonne `numero_bon_commande` : commandes.

**Aucun identifiant métier** pour les demandes, les lignes, les utilisateurs (l'adresse électronique est une donnée personnelle) et les intérims.

---

## 7. Comparaison des solutions de masquage

**Principe commun :** conserver les clés primaires numériques et toutes les clés étrangères. Ne changer que l'identifiant public utilisé dans les URL.

| Critère | A. UUID ou ULID public (nouvelle colonne) | B. Slug métier | C. Encodage réversible (type Hashids ou Sqids) |
|---|---|---|---|
| Sécurité réelle | Non devinable et non séquentiel ; **ce n'est pas un contrôle d'accès**. Évite l'énumération et la divulgation des volumes | Faible : codes lisibles et souvent prévisibles | Faible : simple obscurcissement, décodable si l'alphabet ou le sel fuite ; pas de secret cryptographique |
| Mise en œuvre | Une migration par table (colonne unique), remplissage des lignes existantes, `getRouteKeyName()`, remplacement des `findOrFail($id)` | Pas de migration pour les référentiels (codes existants), mais **impossible pour les demandes, les lignes, les utilisateurs et les intérims** (aucun code) | Pas de migration ; une dépendance (paquet d'encodage) ; encodage et décodage à chaque lien et lecture |
| Performances | Index unique ; impact négligeable aux volumes de GESTOK. ULID préférable (trié par date, index plus compact) | Index unique déjà présent | Calcul très léger, pas de requête supplémentaire |
| Lisibilité | Faible (26 à 36 caractères) | Bonne (`/articles/PAP-A4`) | Moyenne (`/demandes/k5XqZ`) |
| Compatibilité Laravel 10 | Native : `HasUlids` et `HasUuids` avec `uniqueIds()` sur une colonne secondaire, liaison automatique par `getRouteKeyName()` | Native (`getRouteKeyName()` = `code`) | Paquet tiers ; liaison personnalisée (`resolveRouteBinding`) |
| Impact sur la base | Une colonne et un index par table concernée | Aucun ; risque si un code change (liens cassés) ou contient des caractères spéciaux | Aucun |
| API et intégrations | Aucune API publique recensée (seulement les routes AJAX internes) ; identifiants stables | Liens instables si les codes sont modifiés | Stable tant que la configuration ne change pas ; un changement de sel casse tous les liens |
| Migration | Progressive, table par table, avec remplissage | Immédiate pour les référentiels, impossible pour les autres | Immédiate, mais globale |
| Anciens liens | Redirection possible pendant une période (accepter l'ancien identifiant, puis rediriger), au prix d'un maintien du risque d'énumération pendant cette période | Idem | Idem |

**Recommandation :** **solution A (ULID public)**, ciblée sur les ressources dont l'identifiant révèle une information ou dont l'énumération a un intérêt :
- en priorité : demandes, lignes de demande, utilisateurs, commandes, intérims ;
- les référentiels (articles, agences, départements, services, fournisseurs, catégories, types) peuvent rester en identifiants numériques : faible sensibilité, accès déjà réservé.

Écarter B comme solution générale (non applicable aux demandes), et C (faux sentiment de sécurité, dépendance supplémentaire).

**Préalable :** décider du **numéro public de la demande**. Le motif « Livraison demande N° {id} » et le contrôle anti-rejeu reposent sur l'identifiant interne. On peut soit le conserver comme numéro interne affiché, soit créer un vrai numéro métier (par exemple `DEM-2026-000125`). Sans cette décision, l'identifiant resterait visible dans les mouvements même s'il disparaît des URL.

### 7.1 Migration progressive, module par module

Elle est possible, car toutes les résolutions sont manuelles et localisées. Pour chaque module :
1. Migration : colonne `public_id` (ULID) unique et nullable, remplissage, puis passage à non nullable.
2. Modèle : `HasUlids` avec `uniqueIds(): ['public_id']`, et `getRouteKeyName(): 'public_id'`.
3. Contrôleurs : remplacer `findOrFail($id)` par une résolution par `public_id`, ou passer à la liaison automatique. **Les autorisations sont inchangées.**
4. Vues : `route('…', $x)` au lieu de `$x->id` (le modèle fournit sa clé de route), et sélecteurs JavaScript.
5. Période de transition facultative : accepter l'ancien identifiant numérique et rediriger vers le nouveau.
6. Tests du module.

Ordre suggéré : intérims (1 route) en pilote, puis lignes de demande, demandes, commandes, utilisateurs.

---

## 8. Impacts techniques et risques

| Sujet | Risque | Atténuation |
|---|---|---|
| 1. Stock | Des demandes porteront sur des articles épuisés : charge du gestionnaire, attentes du demandeur | Afficher le stock disponible à titre indicatif (sans blocage) ; la livraison reste le contrôle |
| 1. Stock | Tests existants qui verrouillent le comportement actuel : `LignesDemandeTest::test_ajout_controle_de_stock_existant_inchange` (l. 406) et `test_modification_controle_de_stock_existant_inchange` (l. 463) | À réécrire selon la nouvelle règle, avec accord explicite |
| 1. Stock | Liste d'articles élargie : articles sans prix ni stock de sécurité ? | Décision : garder ou non les filtres `prix_unitaire` et `stock_securite` (§ 11) |
| 2. Rejets | Ajout d'un historique : nouvelle table et migration | Table dédiée en ajout seul, sans toucher au circuit |
| 2. Rejets | Motif obligatoire côté serveur : refus de requêtes aujourd'hui acceptées | Message de validation clair ; l'interface l'exige déjà |
| 3. URL | Régressions sur 66 routes, 105 liens, AJAX, identifiants de fenêtres, signets d'utilisateurs | Migration progressive par module ; tests de routes ; redirection temporaire |
| 3. URL | Croire à une protection | Rappel : les politiques et capacités restent la seule protection (§ 6.2) |
| 3. URL | Motif des mouvements et anti-rejeu liés à l'identifiant | **Ne pas** changer le motif sans migration des mouvements existants ; décision du § 11 |

---

## 9. Corrections recommandées, par priorité

**Rien n'est appliqué.**

| Priorité | N° | Correction minimale proposée | Fichiers |
|---|---|---|---|
| **P1** | S1, S2 | Supprimer les deux contrôles bloquants `quantite > stock_disponible`. Garder les autres règles : entier ≥ 1, article unique dans la demande, demande modifiable, propriétaire | `ArticleDemandeController::store` (l. 51-52) et `update` (l. 138-152) |
| **P1** | S3 | Retirer le filtre `stock_disponible > 0` de la liste des articles proposés, en gardant `archiver = 0`. Afficher éventuellement le stock à titre indicatif dans le libellé de l'option | `DemandeController::show` (l. 438) ; `demandes/show.blade.php` (listes) |
| **P1** | S3 (effet de bord) | La fenêtre de modification d'une ligne doit toujours proposer l'article actuel de la ligne. La suppression du filtre suffit, à vérifier pour les articles archivés | `demandes/show.blade.php` (environ l. 503-513) |
| P2 | S5 | Corriger les messages « … et stock mis à jour » | `ArticleDemandeController`, l. 63 et 198 |
| P2 | Rejets | **Motif obligatoire côté serveur** (`required|string|max:…`) dans les trois rejets | `rejeterSuperieur`, `rejeterGestionnaire`, `rejeterFinale` |
| P2 | Rejets | **Historique des décisions** : table `historique_demandes` (demande, action, ancien et nouveau statut, auteur, date, motif), alimentée par les rejets, validations, soumissions, livraison et réception | Nouvelle migration et nouveau modèle ; écritures dans les actions existantes, sans changer les transitions |
| P2 | Rejets | Affichage du motif : libellé « Valideur final » au lieu de « Demandeur » ; afficher le **dernier** rejet, idéalement depuis l'historique ; ne plus afficher un motif périmé après une nouvelle soumission | `demandes/show.blade.php`, l. 84-108 et 287-297 |
| P3 | S4 | Selon la décision : garder la borne du navigateur sur les quantités accordées, ou la remplacer par « accordée ≤ demandée » validé côté serveur, sans borne de stock | `demandes/show.blade.php`, l. 636-637 ; `DemandeController::valider` |
| P3 | Rejets | Après un rejet final : décider de remettre à `null` ou non les quantités accordées, et les auteurs et dates des validations annulées | `rejeterFinale`, `rejeterGestionnaire` |
| P4 | URL | Décider du numéro public des demandes, puis ULID public progressif (§ 7.1), en commençant par un module pilote | Migrations, modèles, contrôleurs, vues, module par module |

---

## 10. Plan de tests de non-régression

### Sujet 1 : stock

- **Ajout :** quantité supérieure au stock (stock 0, stock 5 pour 10) **acceptée** ; quantité nulle, négative ou non entière refusée ; article déjà présent refusé ; demande d'autrui (403) ou déjà validée par le supérieur refusée ; **aucun mouvement de stock**.
- **Modification :** mêmes cas ; l'article d'une ligne à stock nul reste sélectionné et n'est pas changé.
- **Liste des articles :** articles à stock nul présents ; articles archivés absents.
- **Soumission et validations :** inchangées, avec stock insuffisant.
- **Livraison :** tous les tests de `LivraisonDemandeTest` et `LivraisonConcurrenceTest` restent verts (refus global, zéro ignoré, tout à zéro livré, réapprovisionnement puis livraison).
- **Parcours complet** avec une demande au-delà du stock :
  - livraison refusée sans mouvement ;
  - réapprovisionnement, puis livraison ;
  - états de stock et mouvements cohérents.

### Sujet 2 : rejets

- Pour chacun des trois rejets :
  - statut d'entrée obligatoire (403 sinon) ;
  - propriétaire refusé ; rôle non habilité refusé ;
  - retour « En préparation » ; indicateurs remis à 0 ;
  - motif vide refusé côté serveur, après correction ;
  - auteur et date enregistrés dans l'historique, après correction.
- Rejet puis correction, nouvelle soumission et parcours complet jusqu'à la livraison.
- Plusieurs rejets successifs : l'historique conserve tous les motifs ; la fiche affiche le dernier, avec le bon acteur.
- Une demande livrée ou clôturée ne peut être ni rejetée ni rouverte.
- Tests existants verts : `CircuitDemandesTest`, `ValidationEtRolesTest`, `DoubleValidateurSuperieurTest`, `DemandesValideesTest`, `WorkflowsDemandesTest`.

### Sujet 3 : URL

- Pour chaque module migré :
  - toutes les routes répondent avec l'identifiant public ;
  - l'ancien identifiant redirige ou renvoie 404, selon la décision ;
  - **les autorisations sont inchangées** : la matrice d'accès (`MatriceAccesModulesTest`) et les accès croisés (demande d'une autre entité, commande non réceptionnée pour le Consultant) restent refusés ;
  - les liens des vues, l'AJAX (`/departements/{x}/services`), les fenêtres, les exports et la visionneuse PDF fonctionnent.
- Anti-rejeu de la livraison et motif des mouvements inchangés.
- Comparaison des écrans au pixel près (le design ne doit pas bouger).

---

## 11. Décisions métier à confirmer avant toute implémentation

| N° | Décision | Options |
|---|---|---|
| D1 | Supprimer tout contrôle de stock à l'ajout et à la modification d'une ligne (S1, S2) | Oui (règle attendue) ; ou avertissement non bloquant, à préciser |
| D2 | Articles proposés au demandeur (S3) | Tous les articles non archivés ; ou garder les filtres « prix renseigné » et « stock de sécurité renseigné » |
| D3 | Afficher le stock disponible au demandeur ? | Oui, à titre indicatif ; ou non |
| D4 | Quantités accordées par le gestionnaire (S4) | Garder la borne « stock disponible » du navigateur ; ou seulement « accordée ≤ demandée », validé côté serveur ; ou aucune borne |
| D5 | Motif de rejet obligatoire côté serveur ? Longueur maximale ? | Recommandé : obligatoire |
| D6 | Créer un historique des décisions sur les demandes ? Quelles actions tracer ? | Recommandé : toutes les transitions (soumission, validations, rejets, livraison, réception) |
| D7 | Après un rejet final : remettre à zéro les quantités accordées ? Et les auteurs et dates des validations annulées ? | À trancher |
| D8 | Numéro public des demandes | Garder l'identifiant interne comme numéro affiché ; ou créer un numéro métier |
| D9 | Masquage des identifiants : périmètre, solution (ULID recommandé), traitement des anciens liens | Modules prioritaires ; redirection temporaire ou 404 |

---

## 12. Synthèse des décisions à prendre avant toute implémentation

1. **Sujet 1 (prioritaire) :** confirmer D1 à D4. La correction minimale tient en trois points de code (deux contrôles à retirer, un filtre à retirer) et à la réécriture des deux tests qui verrouillent l'ancien comportement. **La livraison n'a pas à être modifiée** : elle applique déjà la règle attendue.
2. **Sujet 2 :** confirmer D5 à D7. Le circuit est sûr ; les améliorations portent sur la traçabilité (motif obligatoire, historique, affichage correct du motif) **sans modifier les statuts ni les transitions**.
3. **Sujet 3 :** confirmer D8 puis D9, et lancer d'abord un module pilote. Le masquage améliore la discrétion des URL, mais **ne remplace pas** les autorisations serveur, qui restent la seule protection des ressources.

*Ce rapport ne contient que des constats tirés du code et des tests existants. Aucune modification n'a été faite.*

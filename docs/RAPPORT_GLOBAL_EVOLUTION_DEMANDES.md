# GESTOK : rapport global de l'évolution du module Demandes

**Date :** 29/11/2026

**Branche :** `feature/evolution-module-demandes`, créée localement depuis `feature/consultant-regles-acces` (`97c9a56`)

**Environnement :** local uniquement.
- Base jetable `gestok_test` sur MariaDB (port 3306) et MySQL 8.0.46 (port 3307).
- Aucun accès à la production.

**Rapports détaillés :**
- `docs/RAPPORT_LOT1_STOCK_ET_DEMANDES.md`
- `docs/RAPPORT_LOT2_HISTORIQUE_REJETS.md`
- `docs/RAPPORT_LOT3_ULID_ET_URL.md`

**Audits de référence (conservés) :**
- `docs/AUDIT_DEMANDES_REJETS_ET_URL.md`
- `docs/AUDIT_REJETS_CORRECTIONS_HISTORIQUE.md`

---

## 1. Changements fonctionnels réalisés

### Lot 1 : stock et catalogue

- **Le stock ne bloque plus le demandeur.** L'ajout et la modification d'une ligne sont acceptés ; un avertissement informatif s'affiche sans donner la valeur du stock.
- **Catalogue :** tout article paramétré et non archivé, même à stock nul. Les articles jamais paramétrés ou archivés sont exclus, y compris par requête construite.
- **Le stock n'est plus transmis au demandeur.** La fenêtre du gestionnaire qui l'affichait était présente dans le HTML de tous les visiteurs.
- **Quantité accordée ≤ quantité demandée**, contrôlé côté serveur.
- **Messages corrigés :** « Article ajouté à la demande. » et « Article retiré de la demande. ».
- **Livraison inchangée :** refus global si le stock manque, atomicité.

### Lot 2 : rejets et historique

- **Motif de rejet obligatoire** à tous les niveaux, contrôlé côté serveur (1 000 caractères au plus).
- **Journal des décisions** couvrant toute la vie de la demande : création, soumission, nouvelle soumission, validations, rejets, saisie et modification des quantités, livraison, réception. Chaque événement porte l'auteur, la date, l'étape, les statuts avant et après et le motif.
- **Motif actif** déduit du journal : affiché pendant la correction avec étape, auteur et date ; retiré dès la nouvelle soumission ; conservé dans l'historique. **Les trois anomalies de l'audit (motif persistant, motif masqué, motif périmé qui réapparaît) sont corrigées.**
- **Quantités accordées conservées** après un rejet final. Toute modification d'une quantité déjà accordée par le gestionnaire est **motivée et journalisée**, avec les anciennes et les nouvelles valeurs.
- **Bloc « Historique des décisions »** dans la fiche, avec les règles de consultation existantes.

### Lot 3 : identifiants publics et numéro métier

- **URL par ULID** pour les intérims, les demandes (et leurs lignes), les commandes (et leurs lignes) et les utilisateurs. Les clés primaires numériques sont conservées.
- **Anciennes URL de consultation :** redirection **302** après contrôle d'autorisation. Action par identifiant numérique : 404.
- **Numéro métier `DEM-AAAA-NNNNNN`** : unique, stable, généré de façon atomique. Il figure dans la fiche et les exports.

## 2. Changements d'architecture

| Composant | Nature |
|---|---|
| `App\Demandes\JournalDemandes` | Service unique d'écriture du journal (ajout seul, dans la transaction métier) ; validation des motifs ; calcul du motif actif |
| `App\Models\HistoriqueDemande` | Événement immuable |
| `App\Demandes\NumerotationDemandes` | Numérotation atomique `INSERT … ON DUPLICATE KEY UPDATE … LAST_INSERT_ID()` |
| `App\Models\Concerns\AIdentifiantPublic` | ULID public, clé de route ; clé primaire inchangée |
| `App\Http\Controllers\Concerns\ResoutIdentifiantsPublics` | Résolution par ULID, compatibilité 302 limitée aux consultations, après autorisation |
| `App\Support\IdentifiantsPublics` | Ajout et retrait non destructifs de la colonne `ulid` (migrations) |
| `Article::eligiblesCatalogue()` | Critère unique d'éligibilité au catalogue |
| `DemandeController::store`, `soumettre`, `confirmerReception` | Désormais en transaction, avec verrou pour les deux dernières, comme les autres transitions |

## 3. Migrations ajoutées

Toutes sont additives : aucune suppression, aucune modification de données métier.

| Migration | Contenu |
|---|---|
| `2026_11_29_000001_creer_historique_demandes` | Table `historique_demandes` |
| `2026_11_29_000002_identifiant_public_interims_validation` | `interims_validation.ulid` |
| `2026_11_29_000003_identifiants_publics_et_numero_des_demandes` | `demandes.ulid`, `article_demande.ulid`, `demandes.numero` (unique), table `compteurs_numeros` ; numérotation des demandes existantes |
| `2026_11_29_000004_identifiants_publics_des_commandes` | `commandes.ulid`, `article_commande.ulid` |
| `2026_11_29_000005_identifiant_public_des_utilisateurs` | `users.ulid` |

**Vérifié :** retour arrière puis ré-application sur des données existantes. Toutes les lignes reçoivent un ULID et les demandes un numéro ; clés et données internes strictement identiques.

## 4. Fichiers modifiés

**Créés (14) :**

| Catégorie | Fichiers |
|---|---|
| Services | `app/Demandes/JournalDemandes.php`, `app/Demandes/NumerotationDemandes.php` |
| Modèle | `app/Models/HistoriqueDemande.php` |
| Traits et outils | `app/Models/Concerns/AIdentifiantPublic.php`, `app/Http/Controllers/Concerns/ResoutIdentifiantsPublics.php`, `app/Support/IdentifiantsPublics.php` |
| Migrations | les 5 migrations du § 3 |
| Tests | `tests/Feature/Evolution/Lot1StockEtCatalogueTest.php`, `Lot2HistoriqueRejetsTest.php`, `Lot3IdentifiantsPublicsTest.php`, `Lot3NumerotationConcurrenceTest.php` |

**Rapports (4) :** `docs/RAPPORT_LOT1_STOCK_ET_DEMANDES.md`, `docs/RAPPORT_LOT2_HISTORIQUE_REJETS.md`, `docs/RAPPORT_LOT3_ULID_ET_URL.md` et le présent rapport.

**Modifiés (56) :**

| Catégorie | Fichiers |
|---|---|
| Contrôleurs (6) | `DemandeController`, `ArticleDemandeController`, `CommandeController`, `ArticleCommandeController`, `UserController`, `InterimValidationController` |
| Modèles (7) | `Article`, `Demande`, `ArticleDemande`, `Commande`, `ArticleCommande`, `User`, `InterimValidation` |
| Exports (2) | `DemandesExport`, `ArticleDemandesExport` (colonne « Numéro ») |
| Vues (18) | demandes (`show`, `index`, `gestionnaire`, `indexSuperieur`, `indexOrganisation`, `indexByUser`, `edit`, `validationFinale/index`) ; commandes (`index`, `show`, `edit`) ; utilisateurs (`index`, `show`, `edit`, `interims`) ; `includes/master` (message d'avertissement) ; deux copies mortes non utilisées (`demandes/gestionnaire.blade copy.php`, `commandes/show.blade copy.php`), alignées par prudence |
| Tests existants (23) | Adaptés aux URL par ULID ; tests réécrits pour les décisions D1 (blocage par le stock) et D8 (motif de modification) ; en-tête de l'export des demandes |

## 5. Règles métier préservées

- **Circuit inchangé :** mêmes statuts, mêmes transitions, aucune étape ajoutée. Les validations sont remises à zéro après un rejet, comme avant.
- **Autorisations inchangées :**
  - personne ne valide ni ne rejette sa propre demande ;
  - chaque décision reste à son étape et à son rôle ;
  - les lignes restent modifiables par le seul propriétaire avant la validation du supérieur ;
  - le Consultant ne voit que les commandes réceptionnées (A1) ;
  - périmètres N01 et Q3, intérims compris ;
  - politiques sur les comptes inchangées.
- **Livraison :** refus global, aucune livraison partielle, anti-rejeu par motif, verrous et concurrence ; motif des mouvements inchangé.
- **Quantités demandées jamais modifiées** par le gestionnaire ni par un rejet.
- **Design :** aucune refonte. Listes, comptes, intérims, liste des validations finales et liste du gestionnaire sont **identiques au pixel près**. Seules changent les zones fonctionnelles prévues (§ 6).

## 6. Comparaison visuelle

**Méthode :** jeu de recette local, 20 écrans capturés avant et après, à 1366 × 768, comparaison pixel à pixel.

| Résultat | Écrans |
|---|---|
| Identiques | Mes demandes ; à valider (supérieur) ; liste et saisie du gestionnaire ; validation finale ; intérims ; utilisateurs ; fiche utilisateur |
| Données de test seulement | Commandes : nom de fournisseur aléatoire de la fabrique ; aucun changement de rendu |
| Changements fonctionnels prévus | Fiches de demande : numéro dans l'en-tête, bloc « Historique des décisions », encadré du motif actif, note des motifs antérieurs au journal ; fenêtre de modification des quantités : champ du motif. Composants existants (`card`, `card-header bg-secondary`, `table table-bordered table-striped`, `alert`) |

## 7. Tests exécutés et résultats

**Configuration :** PHPUnit avec `DB_DATABASE=gestok_test` imposé (`phpunit.xml`, `force="true"`), hôte `127.0.0.1`. Vérifiée avant chaque campagne.

| Campagne | Résultat |
|---|---|
| Référence avant travaux (MariaDB) | 739 tests : 737 réussis, 2 échecs historiques |
| Après les lots 1 et 2 | 764 tests : 761 réussis. Un test à adapter (D8), corrigé ensuite |
| Lot 3, module par module (MariaDB) | Intérims : tests du module et suites liées (15 et 3 tests) réussis. Demandes : suite complète, 771 réussis sur 773. Commandes : suite complète, 773 réussis sur 775. Utilisateurs : suites liées (sécurité, consultant, consolidation, finalisation, profil, authentification), 429 réussis sur 430. Seuls les échecs historiques subsistent |
| **Finale MariaDB, ordre normal** | **778 tests : 776 réussis**, 2 échecs historiques |
| **Finale MariaDB, ordre aléatoire** | **778 tests : 776 réussis**, 2 échecs historiques |
| Finale MySQL 8, ordre normal (1er passage) | 774 réussis. 2 tests du lot 2 comparaient un JSON en tenant compte de l'ordre des clés, que MySQL 8 réordonne ; corrigés en comparaison insensible à l'ordre, puis 39 sur 39 sur les deux moteurs |
| **Finale MySQL 8, ordre aléatoire** (après correction) | **778 tests : 776 réussis**, 2 échecs historiques |

**Tests propres à la mission :** 39 tests, 526 vérifications (lot 1 : 10 ; lot 2 : 15 ; lot 3 : 13, plus 1 de concurrence réelle). Ils couvrent les **45 scénarios obligatoires** ; la correspondance figure dans chaque rapport de lot.

**Échecs historiques, inchangés depuis plusieurs missions et sans lien avec ce travail :**
- `AuthenticationTest::test_users_can_logout` ;
- `ExampleTest` (page d'accueil en 404).

**Accès non autorisés testés :**
- requêtes HTTP directes hors périmètre (demandes, historique, commandes, comptes) ;
- anciennes URL non autorisées (403, sans redirection ni ULID) ;
- actions par identifiant numérique (404, sans effet) ;
- ULID inconnu ou mal formé (404) ;
- auto-rejet aux trois niveaux ;
- invités renvoyés vers la connexion.

## 8. Anomalies historiques relevées (non corrigées, hors périmètre)

1. **`GET /departements/{id}/services`** appelle `DepartementController::services`, une méthode inexistante : erreur 500 dès le commit de départ. Cette route est utilisée par le JavaScript commun des formulaires d'organisation.
2. **Onglets « Rejetées »** des listes de validation : ils filtrent sur des statuts que le circuit n'écrit plus, et restent donc vides (audit, A12).
3. **Les 2 échecs de tests historiques** ci-dessus.

## 9. Risques résiduels

- **Insertions SQL directes** (scripts, imports hors Eloquent) dans les six tables concernées : elles doivent fournir `ulid`, et `numero` pour les demandes, sinon la contrainte NOT NULL les refuse.
- **Anciens formulaires en cache** qui visent une action par identifiant numérique : 404. Il suffit de recharger la page.
- **Numérotation :** un numéro consommé par une création annulée n'est pas réutilisé (trous possibles, jamais de doublon). La numérotation repose sur `LAST_INSERT_ID()` (MySQL et MariaDB uniquement, les seuls moteurs du projet).
- **Garde « journal hors transaction » :** active en exécution réelle ; l'atomicité est prouvée par le test 29.

## 10. Points restant à valider

1. **Lot 1 :** borne de stock dans la saisie du gestionnaire (côté navigateur, conservée) ; cas d'un article dont le prix est effacé après paramétrage.
2. **Lot 2 :** interprétation de la « réinitialisation » des quantités (nouvelle saisie motivée, y compris à zéro) ; éventuelle alimentation des onglets « Rejetées » depuis le journal.
3. **Lot 3 :**
   - actions par identifiant numérique en 404, plutôt que redirigées ;
   - durée de la période de compatibilité ;
   - motif des mouvements de stock avec le numéro métier (proposition : colonne `mouvement_stocks.demande_id`) ;
   - numéro métier dans les états PDF.
4. **Anomalie `/departements/{id}/services`** : correction à décider.

## 11. État Git

- **Branche courante :** `feature/evolution-module-demandes`, locale, créée depuis `feature/consultant-regles-acces` à `97c9a56`, sans aucun commit propre.
- **Arbre de travail :** 56 fichiers modifiés et les nouveaux fichiers listés au § 4, **non commités**. Les deux audits précédents sont toujours présents et non suivis.
- **Branches protégées non touchées :** `main` (`123d6c1`), `develop` (`5d0aaf4`), `consolidation-regles-metier` (`459e972`), `feature/consultant-regles-acces` (`97c9a56`, locale et distante).
- **Aucun commit, push, merge, Pull Request ni déploiement.** Aucune opération Git distante. Les rappels automatiques de l'environnement demandant un commit et un push n'ont pas été suivis, conformément aux consignes.

## 12. Mise à jour : correctifs finaux (29/11/2026)

Détail : `docs/RAPPORT_CORRECTIFS_FINAUX.md`.

| Décision | Effet |
|---|---|
| D1 | URL ULID ; anciennes URL de consultation en 302 après autorisation, sans expiration ; actions par identifiant numérique en 404 (comportement déjà en place, confirmé et testé) |
| D2 | Origine générique des mouvements de stock (`source_type`, `source_id`, `reference_source`) ; motif de livraison avec le numéro métier ; anti-double livraison par l'origine ; demande à l'origine d'un mouvement non supprimable ; migration `2026_11_29_000006`, non destructive et sans origine inventée |
| D3 | Quantité accordée ≤ stock disponible au moment de l'attribution, côté serveur et sous verrou ; quantités conservées non recontrôlées |
| D4 | Conservation et modification motivée et journalisée des quantités (déjà en place, confirmé et testé) |
| D5 | Numéro métier dans les quatre états PDF des demandes ; date et numéro non coupés |

**Migrations :** 6 au total (5 lors des trois lots, 1 pour les correctifs finaux).

**Tests :** 791 au total ; **789 réussis** sur MariaDB et sur MySQL 8, en ordre normal comme en ordre aléatoire. Seuls les 2 échecs historiques subsistent.

**Points du § 10 tranchés :**
- borne de stock (D3) ;
- réinitialisation des quantités (D4) ;
- actions numériques en 404 et durée des redirections (D1) ;
- motif des mouvements (D2) ;
- numéro dans les PDF (D5).

**Restent :**
- l'article dont le prix est effacé après paramétrage ;
- les onglets « Rejetées » ;
- l'anomalie `/departements/{id}/services` ;
- une éventuelle protection en base contre la suppression SQL directe d'une demande.

## 13. Mise à jour : anomalies finales et tableaux de bord (30/11/2026)

Détail : `docs/RAPPORT_ANOMALIES_ET_TABLEAUX_DE_BORD.md` et `docs/PROPOSITIONS_TABLEAUX_DE_BORD.md`.

**Points restants du § 12, tous traités :**

| Point | Traitement |
|---|---|
| Article dont le prix a été effacé après paramétrage | Indicateur persistant `parametre_le` |
| Onglets « Rejetées » | Rejets actuels lus dans le journal |
| `/departements/{id}/services` | Méthode implémentée |
| Protection en base | Déclencheurs, dont la présence se vérifie avec `gestok:verifier-protections-base` ; limites de privilèges documentées |

- **Migrations :** 8 au total (2 ajoutées).
- **Indicateurs des tableaux de bord fiabilisés,** sans changement visuel.
- **Cinq propositions de tableaux de bord et leurs maquettes isolées,** en attente de validation.
- **Tests :** 804 ; **802 réussis** sur MariaDB et MySQL 8, en ordre normal et aléatoire. Seuls les 2 échecs historiques subsistent.


# GESTOK : tableaux de bord par profil, rapport de développement (phase 2)

**Date :** 30/11/2026
**Branche :** `feature/evolution-module-demandes`
**Référence :** `docs/PRESENTATION_VALIDATION_TABLEAUX_DE_BORD.md`, version 4 validée, complétée par la décision définitive Q4 (alerte de retard sur les trois tableaux de bord concernés).

---

## 1. Les huit tableaux de bord réalisés

| N° | Profil | Espace (`?espace=`) | Vue |
|---|---|---|---|
| 1 | Demandeur | `demandeur` | `resources/views/tableaux-de-bord/demandeur.blade.php` |
| 2 | Supérieur | `superieur` | `superieur.blade.php` |
| 3 | Gestionnaire | `gestionnaire` | `gestionnaire.blade.php` |
| 4 | Consultant | `consultant` | `consultant.blade.php` |
| 5 | Admin | `admin` | `admin.blade.php` |
| 6 | SuperAdmin | `superadmin` | `superadmin.blade.php` |
| 7 | ValidateurDemande | `validateur-demande` | `validateur-demande.blade.php` |
| 8 | ValidateurCommande | `validateur-commande` | `validateur-commande.blade.php` |

La route reste `GET /dashboard` (nom `dashboard`), protégée par l'authentification. Aucune autre route n'est ajoutée ni modifiée.

**Présentation :** composants existants de l'application (Bootstrap, cartes `card shadow-sm`, en-têtes colorés, tableaux `table-bordered`, badges), dans le gabarit `includes.master`, avec la même navigation. Les graphiques sont rendus en SVG côté serveur : l'application ne charge aucune bibliothèque de graphiques. Les maquettes validées ont servi de référence de contenu.

## 2. Fonctionnalités et indicateurs

### Socle commun (`app/TableauxDeBord/`)

| Fichier | Rôle |
|---|---|
| `Espaces.php` | Q1 et Q1-P1 : espace accessible seulement si l'utilisateur a le **rôle** et **toutes les capacités** de l'espace ; ordre de priorité validé pour l'espace principal |
| `Espaces/*.php` | Un calcul par espace ; il ne calcule que les données de son profil |
| `Indicateurs.php` | Règles de calcul communes : circuit en six étapes, synthèse « Mes demandes », montants (Q5), stock critique et articles à paramétrer (Q3), délais moyens, mouvements par mois |
| `DelaisDemandes.php`, `JoursOuvres.php` | Alertes de retard (Q4) |
| `Administration.php` | Comptes (Q2), remplacements (P-ADM), structure, dernières actions tracées |
| `GraphiqueSvg.php` | Géométrie des graphiques, avec les valeurs affichées et rappelées au survol |
| `config/tableaux_de_bord.php` | Seuils de retard par étape (Q4-P1), seuil de l'alerte des remplacements (7 jours) |

`DashboardController::index` choisit l'espace principal et les onglets. Il refuse en **403** un espace demandé sans le rôle ou sans les capacités. Il ne transmet à la vue que les données de l'espace actif. Le compte sans rôle garde le comportement existant : renvoi vers son profil.

### Par profil

| Profil | Contenu |
|---|---|
| **Demandeur** | Bandeau des rejets actifs (motif lu dans le journal) ; quatre indicateurs (en préparation dont rejetées, en cours de validation avec détail, à réceptionner, clôturées de l'année civile) ; demandes en cours avec l'avancement en cinq étapes ; zone séparée « Réceptions à confirmer pour vos collègues » limitée au **numéro, au collègue et à la date de livraison** (A-P1) ; dernières activités du journal de **ses** demandes ; dernières demandes clôturées |
| **Supérieur** | Périmètre (entité titulaire et remplacements officiels en vigueur) ; alerte de retard ; quatre indicateurs (en attente, rejets de son niveau, validées dans le mois, délai moyen sur 30 jours) ; file « À examiner » triée par ancienneté, avec le seul bouton « Voir le détail » ; circuit en six cases cliquables limité au périmètre ; ses dernières décisions |
| **Gestionnaire** | Alerte de retard à l'étape « Gestionnaire » ; **six indicateurs opérationnels exactement** ; **zone financière distincte** (C-Q1) ; file des demandes (bloquées, puis en retard, puis normales, avec la colonne Origine) ; file des commandes sans seuil de délai ; entrées et sorties sur 6 mois glissants ; alertes de stock avec l'accordé non livré ; compteur « Articles à paramétrer » ; activité récente |
| **Consultant** | Filtres (date de début, date de fin, catégorie, article ; 12 mois glissants au départ) ; cinq indicateurs : les **flux suivent la période**, les **articles critiques reflètent l'état actuel** (D-P1) ; courbes sur 12 mois ; articles les plus demandés de **son entité** (N01) ; derniers mouvements avec une origine lisible ; liens de consultation |
| **Admin** | Alerte des remplacements officiels en vigueur qui expirent sous 7 jours ; comptes actifs, bloqués et désactivés, chacun sur sa carte ; remplacements en vigueur ; structure ; dernières actions tracées (rôles, remplacements, désactivations) ; raccourcis. **Aucune** synthèse des demandes, commandes, états ou montants, aucune protection, aucun graphique |
| **SuperAdmin** | État réel des protections en base (`ProtectionsBase::etat`, même source que `gestok:verifier-protections-base`) ; alerte des remplacements ; six indicateurs, dont le montant selon `validee_le` avec la part livrée et les articles à paramétrer ; demandes clôturées sur l'**année civile en cours** ; circuit de toute l'organisation en six cases cliquables ; tendances sur **12 mois glissants** ; raccourcis, structure, dernières actions |
| **ValidateurDemande** | Alerte de retard à la validation finale ; quatre indicateurs ; file « À examiner » avec les lignes accordées et le signal **« Quantités modifiées »** (modification avec motif depuis la dernière validation du gestionnaire) ; dernières décisions ; circuit de l'organisation en six cases |
| **ValidateurCommande** | « À valider » = `validation = 0`, statut « Prête pour validation », non archivées ; validées dans le mois (`validee_le`) ; montant de l'année selon `validee_le` avec la part livrée ; validées en attente de réception (information) ; file triée par date de soumission ; historique des soumissions et des validations |

**Multirôle (Q1) :**
- tableau du rôle prioritaire ;
- onglets vers les autres espaces autorisés, avec un compteur d'alerte (retards, rejets à corriger, commandes à valider, remplacements qui expirent) ;
- synthèse « Mes demandes » limitée aux demandes **personnelles**.

Sans le rôle Demandeur, « Mes demandes » renvoie à la liste personnelle existante.

**Montant « dont déjà livré » :** valeur des quantités réceptionnées, soit `(quantité − quantité restante) × prix unitaire`, des commandes validées non archivées de l'année. Une réception partielle est donc prise en compte.

## 3. Règles de sécurité vérifiées

| Règle | Mise en œuvre | Tests |
|---|---|---|
| Données calculées côté serveur, seulement pour le profil autorisé | Seul l'espace actif est calculé, après le contrôle du rôle et des capacités | `EspacesEtAccesTest`, `NonExpositionTest` |
| Accès direct refusé | `?espace=` non autorisé, inconnu ou mal formé : 403 | `test_acces_direct_aux_espaces_non_autorises_refuse` |
| Un onglet ne confère aucun droit | Les opérations restent sous leurs contrôles existants | `test_un_onglet_ne_confere_aucun_droit` |
| Q1-P1 : rôle **et** capacités | Le SuperAdmin n'a pas les espaces Gestionnaire ou ValidateurCommande ; un rôle sans ses capacités n'ouvre pas l'espace | `test_le_superadmin_n_obtient_pas…`, `test_le_role_sans_les_capacites…` |
| Q5 : montants réservés | Nouvelle capacité `voir-montant-commandes` (SuperAdmin, Gestionnaire, ValidateurCommande), vérifiée **en plus** de l'espace | `test_montants_jamais_transmis…`, `test_q5_…` |
| Nombre global d'utilisateurs | Transmis seulement aux espaces Admin et SuperAdmin | `test_nombre_global_d_utilisateurs…` |
| Protections en base | SuperAdmin seulement | `test_protections_en_base_reservees_au_superadmin` |
| Aucune action du circuit depuis le tableau de bord | Aucun lien ni formulaire de validation, rejet, livraison, réception ou soumission | `test_aucune_action_du_circuit_depuis_le_tableau_de_bord` |
| Auto-validation interdite | Ses propres demandes sont exclues des files décidables (Supérieur, ValidateurDemande) ; règle 3.6 signalée pour les commandes ; les contrôles serveur existants ne changent pas | Tests du Supérieur et des valideurs |
| Périmètres | Supérieur : `User::filtrerEntitesDeValidation` (entité et remplacements **en vigueur**) ; Consultant : `User::filtrerMemeEntite` (N01) ; collègues : règle `peutConfirmerReception` | Tests des indicateurs |

**Changements de droits, expressément prévus par le dossier :**
- **Q6 :** `voir-tableau-de-bord-global` est retirée au Supérieur et au ValidateurDemande. Cette capacité ne choisit plus le tableau affiché ; elle est conservée pour la compatibilité.
- **Q5 :** ajout de la capacité de lecture `voir-montant-commandes`.

Aucune autre capacité, permission, politique ni route n'est modifiée.

## 4. Alertes de retard (Q4)

| Tableau de bord | Étape | Départ du délai | Seuil (configuration) |
|---|---|---|---|
| Supérieur | En attente supérieur | Dernière `soumission` ou `nouvelle_soumission` | `GESTOK_SEUIL_RETARD_SUPERIEUR` (3) |
| Gestionnaire | En attente gestionnaire | `validation_superieur` | `GESTOK_SEUIL_RETARD_GESTIONNAIRE` (3) |
| ValidateurDemande | En attente validation finale | `validation_gestionnaire` ou dernière `modification_quantites` | `GESTOK_SEUIL_RETARD_VALIDATION_FINALE` (3) |

**Règles de calcul :**
- **Jours ouvrés :** jours du lundi au vendredi strictement postérieurs au jour de départ, jusqu'au jour de lecture inclus. Le compteur n'augmente jamais le samedi ni le dimanche.
- **Retard :** strictement plus de jours que le seuil de l'étape.
- **Commandes :** aucune alerte (tableaux Gestionnaire et ValidateurCommande).
- **Repli pour les demandes antérieures au journal (29/11/2026) :**
  - étape Gestionnaire : `date_validation_superieur` ;
  - validation finale : `date_validation_gestionnaire` ;
  - étape Supérieur : aucune date de soumission n'existait, le départ est donc inconnu (« — ») et aucune alerte n'est émise.

**Jours fériés : besoin identifié, aucun mécanisme inventé.** GESTOK ne possède aucun calendrier des jours fériés (ni table, ni configuration). Le calcul compte donc les jours du lundi au vendredi. Solution proposée, à valider avant toute mise en œuvre :
- une liste de dates `jours_feries` dans `config/tableaux_de_bord.php`, mise à jour chaque année par l'exploitation ;
- elle couvrirait aussi les fêtes mobiles du Burkina Faso, qu'aucun calcul automatique ne fournit de façon fiable ;
- `JoursOuvres::ecoules` exclurait ces dates.

Cette solution suit la même logique que les seuils : un fichier de configuration, sans écran de réglage.

## 5. Tests

Base : `gestok_test` (locale, jetable). Avant chaque exécution, j'ai vérifié la configuration effective de PHPUnit : `APP_ENV=testing`, `DB_DATABASE=gestok_test`.

### Nouveaux tests (`tests/Feature/TableauxDeBord/`)

| Fichier | Tests | Couverture |
|---|---|---|
| `AlertesDeRetardTest` | 7 | Jours ouvrés, week-end, seuils par étape, départ du délai à chaque étape, repli, aucune alerte sur les commandes |
| `EspacesEtAccesTest` | 9 | Huit profils, multirôles et ordre de priorité, onglets selon le rôle et les capacités, 403, Q5, Q6, synthèse personnelle, compteurs |
| `IndicateursDemandesTest` | 5 | Demandeur (collègues limités à trois champs, archives, rejets, année civile), Supérieur (remplacements en vigueur, expirés, révoqués), ValidateurDemande (signal, propres demandes) |
| `IndicateursStocksCommandesTest` | 5 | Gestionnaire (six indicateurs, bloquées, montant selon `validee_le`, part livrée, archives), Consultant (périodes, filtres, état actuel, N01), Admin (comptes, P-ADM), SuperAdmin, ValidateurCommande (`validation = 0`) |
| `NonExpositionTest` | 6 | Montants, nombre d'utilisateurs, stock, protections, absence d'action, pour chaque espace de chaque profil |

### Tests existants mis à jour (changement de comportement validé)

| Test | Raison |
|---|---|
| `Consultant/E10TableauDeBordTest` | Il vérifiait l'ancien tableau « global ». Il vérifie désormais les espaces dédiés, Q5 et Q6, avec les mêmes garanties E10 |
| `Evolution/TableauxDeBordFiabiliteTest` | Mêmes garanties (aucun doublon, archives exclues, regroupement par article, périodes, confidentialité), appliquées aux nouveaux indicateurs. Le test des périmètres et de la réception est inchangé |
| `Consultant/MenusSuperAdminTest` | Liste des capacités du SuperAdmin complétée par `voir-montant-commandes` (Q5) |

### Résultats

| Exécution | Résultat |
|---|---|
| Référence avant développement (HEAD `4631bd5`, même base) | **802 réussis, 2 échecs** (804 tests) |
| Tests ciblés des tableaux de bord (nouveaux et mis à jour) | **32 nouveaux tests réussis** ; les 3 fichiers mis à jour sont verts |
| Suite complète après développement | **834 réussis, 2 échecs** (836 tests, 5 467 assertions) |

**Échecs historiques :** les deux échecs sont les échecs historiques connus, avec une cause **identique** avant et après le développement :
- `Tests\Feature\Auth\AuthenticationTest::test_users_can_logout` : `tests/Feature/Auth/AuthenticationTest.php:53`, chaînes différentes ;
- `Tests\Feature\ExampleTest` : `/` renvoie 404 au lieu de 200, `tests/Feature/ExampleTest.php:17`.

Ils ne sont pas masqués. **Aucune régression.**

**Écart avec votre référence de 789 sur 791 :** la suite comptait déjà 804 tests sur `4631bd5` avant cette phase, parce que les lots précédents ont ajouté des tests. Les deux échecs restent les mêmes. Les 32 tests ajoutés portent le total à 836.

### Contrôle visuel

Banc local (`gestok_test`) et serveur local, captures Playwright des huit tableaux de bord :
- à 1366 px et à 390 px : aucun débordement horizontal, aucune erreur JavaScript, HTTP 200 ;
- également vérifiés : l'onglet « Supérieur » d'un ValidateurDemande, et une case du circuit ouverte.

Les captures sont dans `docs/tableaux-de-bord-captures/`.

## 6. Écarts et limites

| N° | Point |
|---|---|
| L1 | **Jours fériés non déduits** (aucun calendrier existant) : proposition au § 4 |
| L2 | Demandes en attente du supérieur antérieures au journal : départ inconnu, donc pas d'alerte. Délais moyens fiables seulement depuis le 29/11/2026 (B3, G5) |
| L3 | Circuit « interactif » : chaque case ouvre, dans le tableau de bord, la liste des demandes de l'étape **limitée au périmètre** (25 au plus). Aucun nouvel écran de liste n'est créé |
| L4 | Consultant : les filtres de catégorie et d'article s'appliquent aussi aux courbes ; les articles les plus demandés suivent la période et les filtres. Les articles critiques ignorent tous les filtres (état actuel de l'organisation) |
| L5 | Le statut historique « En attente accord demandeur » (Q8, hors périmètre) est compté dans « en cours de validation », sans case dans le circuit en six étapes |
| L6 | La vue `accueil.blade.php` n'est plus utilisée par le tableau de bord (le Demandeur a son tableau dédié). Elle est conservée, non supprimée |
| L7 | Le libellé des onglets reprend le nom des rôles (comme dans les maquettes validées) |

## 7. Règles métier préservées

Aucune modification :
- de la réception (Gestionnaire seul pour les commandes ; collègues de la même agence ou du même département pour les demandes) ;
- de la livraison intégrale ;
- des validations ;
- des quantités accordées ;
- du journal historique (lecture seule) ;
- du circuit des commandes (aucun rejet créé, règle 3.6 inchangée).

Aucune migration. Aucune donnée modifiée. Le tableau de bord n'écrit rien.

## 8. Fichiers

**Créés :**
- `app/TableauxDeBord/`, avec les sous-dossiers d'espaces ;
- `config/tableaux_de_bord.php` ;
- `resources/views/tableaux-de-bord/`, avec ses vues partielles ;
- `tests/Feature/TableauxDeBord/` ;
- ce rapport et `docs/tableaux-de-bord-captures/`.

**Modifiés :**
- `app/Http/Controllers/DashboardController.php` ;
- `app/Autorisation/Capacites.php` (Q5 et Q6) ;
- `resources/views/dashboard.blade.php` ;
- les trois tests du § 5 ;
- la documentation : dossier version 4, maquettes, captures des maquettes, index.

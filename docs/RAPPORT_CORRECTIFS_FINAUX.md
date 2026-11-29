# GESTOK : correctifs finaux des trois lots du module Demandes

**Date :** 29/11/2026

**Branche :** `feature/evolution-module-demandes` (locale ; HEAD `97c9a56`, aucun commit)

**Environnement :** base jetable `gestok_test` uniquement, MariaDB (3306) et MySQL 8.0.46 (3307). Aucun accès à la production.

Cette mission **complète** les trois lots sans les refaire : chaque correctif s'appuie sur l'implémentation existante.

---

## 1. Les cinq décisions appliquées

### D1 : anciennes URL numériques et URL ULID

**Déjà conforme dans le lot 3.** Aucune modification de code n'a été nécessaire ; la décision est confirmée et couverte par de nouveaux tests.

| Cas | Comportement |
|---|---|
| Consultation (GET) par identifiant numérique, utilisateur autorisé | Contrôles d'autorisation habituels, **puis** redirection 302 vers l'URL ULID |
| Consultation sans autorisation | 403 ; aucune redirection, aucun ULID dans la réponse |
| Action (validation, rejet, modification, suppression, livraison…) par identifiant numérique | **404, aucune action exécutée** |
| URL ULID | Fonctionnement normal, contrôles habituels ; jamais de redirection (pas de boucle) |
| ULID inconnu | 404 |

**Durée :** aucune date d'expiration, aucun mécanisme d'expiration automatique. Supprimer ces redirections fera l'objet d'une décision ultérieure.

### D2 : traçabilité générique des mouvements de stock

**Nouvelle structure de `mouvement_stocks`** (migration additive `2026_11_29_000006_tracer_l_origine_des_mouvements_de_stock`) :

| Champ | Type | Rôle |
|---|---|---|
| `source_type` | chaîne (30), nullable | Type d'opération : `DEMANDE`, `COMMANDE`, `MISE_AU_REBUT` ; réservés pour la suite : `INVENTAIRE`, `AJUSTEMENT`, `APPROVISIONNEMENT`, `TRANSFERT` |
| `source_id` | entier, nullable | Identifiant **interne** de la source (relation polymorphique applicative, **sans** clé étrangère SQL) |
| `reference_source` | chaîne (100), nullable | Référence métier recopiée et conservée (`DEM-2026-000125`, numéro de bon de commande) |
| `motif` | texte (existant) | Description lisible |

Index : (`source_type`, `source_id`).

**Mouvements produits par l'application :**

| Opération | `source_type` | `source_id` | `reference_source` | `motif` |
|---|---|---|---|---|
| Livraison d'une demande | `DEMANDE` | id de la demande | `DEM-AAAA-NNNNNN` | `Livraison demande DEM-AAAA-NNNNNN` (n'expose plus l'identifiant interne) |
| Réception d'une commande | `COMMANDE` | id de la commande | numéro de bon | `Réception commande N° {bon}` (inchangé) |
| Mise au rebut | `MISE_AU_REBUT` | — | — | motif saisi (inchangé) |

**Contrôles d'intégrité** (modèle `MouvementStock`, centralisés dans `App\Stock\OrigineMouvement`) :
- type d'origine connu ;
- pour une origine liée à une entité : identifiant et référence obligatoires, source existante ;
- aucun identifiant pour une origine sans entité ;
- origine **non modifiable** une fois enregistrée.

**Anti-double livraison :**
- il ne repose plus sur le texte du motif, mais sur l'origine (`DEMANDE` + identifiant interne) ;
- il reconnaît toujours, pour les sorties antérieures, l'ancien motif exact `Livraison demande N° {id}`, sans faux positif (« N° 12 » contre « N° 1 », motif libre d'un rebut) ;
- verrous et transaction inchangés.

**Protection de la traçabilité :**
- une demande qui a généré un mouvement **ne peut pas être supprimée physiquement** : le modèle lève une exception. L'application ne fait d'ailleurs qu'archiver les demandes, et un compte porteur de demandes ou de mouvements n'est jamais supprimé (règle Q9 existante) ;
- aucun mouvement ne dépend de l'existence de sa demande : pas de clé étrangère, référence recopiée. L'archivage laisse le mouvement et sa référence consultables.

**Mouvements existants (migration non destructive) :** une origine n'est reprise que si elle est **établie sans ambiguïté**, c'est-à-dire motif historique exact **et** source existante :
- `Livraison demande N° {id}` avec une demande existante ;
- `Réception commande N° {bon}` avec une commande existante.

Tous les autres mouvements restent sans origine (aucune référence inventée), et aucun motif existant n'est modifié.

### D3 : quantité accordée limitée au stock disponible

- **Serveur** (`DemandeController::valider`) : toute quantité **attribuée** (nouvelle ou modifiée) est comparée au stock **relu sous verrou** (`lockForUpdate`) au moment de l'attribution. Ordre des verrous : demande, lignes, articles par identifiant croissant, comme pour la livraison (pas d'interblocage).
  - Message : « La quantité accordée pour « X » (8) dépasse le stock disponible (7). »
- **Formulaire** (trois fenêtres du gestionnaire) : borne `max = min(demandée, max(stock, quantité déjà accordée))`.
- **Quantités conservées (D4) :** une valeur conservée après un rejet et **non modifiée** reste acceptée même si le stock a baissé. Toute nouvelle modification volontaire est contrôlée par rapport au stock du moment.
- Les quantités demandées ne sont jamais modifiées.
- La livraison garde son contrôle réel du stock, en tout ou rien.

### D4 : conservation et modification des quantités après rejet

**Déjà conforme dans le lot 2.** Aucune modification de code n'a été nécessaire ; la décision est confirmée et couverte par de nouveaux tests :
- les quantités sont conservées après un rejet et une nouvelle soumission, et affichées dans les champs existants ;
- aucun bouton « Réinitialiser » ;
- modification individuelle par ligne, saisie de zéro permise ;
- motif obligatoire, validé côté serveur, pour toute modification d'une quantité déjà accordée ;
- journal dans la même transaction : demande, article, ancienne et nouvelle quantité, auteur, date et heure, motif.

### D5 : numéro métier dans les états PDF

**Inventaire :** les quatre états PDF des demandes. Aucun n'affichait d'identifiant numérique interne de demande ; le numéro métier y est **ajouté**.

| État (route) | Vue | Ajout |
|---|---|---|
| Demandes par agence (`etats.demandes.par_agence.pdf`) | `etats/demandes/demandes_par_agence.blade.php` | Colonne « N° DEMANDE » après « DATE » ; regroupements et totaux ajustés (`colspan`) |
| Demandes par département (`etats.demandes.par_departement.pdf`) | `etats/demandes/demandes_par_departement.blade.php` | Idem |
| Demandes validées (`etats.demandes.validees.pdf`) | `etats/demandes/demandes_validees.blade.php` | Première colonne « N° demande » |
| Demandes par service (`etats.demandes.par_service.pdf`) | `etats/demandes/demandes_par_service.blade.php` | Idem |

**Mise en page :** le numéro et la date sont protégés contre la coupure de ligne (`white-space: nowrap`). Polices, couleurs, bordures, en-têtes et totaux sont inchangés.

**Contrôle visuel** (12 demandes, libellés et noms longs) : avant la mission, la date se coupait déjà sur deux lignes dans les états par agence et par département. Après, elle tient sur une ligne, le numéro est lisible, le tableau tient sur la largeur de la page et sa hauteur est inchangée.

Les exports Excel des états ne faisaient pas partie de la décision et sont inchangés.

## 2. Migration ajoutée

`2026_11_29_000006_tracer_l_origine_des_mouvements_de_stock.php` : trois colonnes nullables, un index, reprise conservatrice des origines. Le retour arrière (`down`) retire proprement colonnes et index ; il a été vérifié par le test 17.

## 3. Fichiers

**Créés :**
- `app/Stock/OrigineMouvement.php`
- `database/migrations/2026_11_29_000006_tracer_l_origine_des_mouvements_de_stock.php`
- `tests/Feature/Evolution/CorrectifsFinauxTest.php`
- `tests/Feature/Evolution/CorrectifsFinauxTransactionsTest.php`
- ce rapport

**Modifiés :**

| Fichier | Raison |
|---|---|
| `app/Models/MouvementStock.php` | Champs d'origine, contrôles d'intégrité, `source()` |
| `app/Models/Demande.php` | `mouvementsDeStock()`, `aGenereDesMouvementsDeStock()`, interdiction de suppression physique |
| `app/Http/Controllers/DemandeController.php` | Livraison : origine, nouveau motif, anti-double livraison par origine. Saisie : borne du stock sous verrou (D3) |
| `app/Http/Controllers/CommandeController.php` | Origine `COMMANDE` des réceptions |
| `app/Http/Controllers/ArticleController.php` | Origine `MISE_AU_REBUT` |
| `resources/views/demandes/show.blade.php`, `gestionnaire.blade.php`, `index.blade.php` (et la copie morte `gestionnaire.blade copy.php`) | Borne `max` des quantités accordées (D3) |
| `resources/views/etats/demandes/*.blade.php` (4) | Numéro métier (D5) |
| `tests/Feature/L14/LivraisonDemandeTest.php`, `LivraisonConcurrenceTest.php`, `tests/Feature/Finalisation/WorkflowsDemandesTest.php` | Sorties retrouvées par leur origine, et non plus par l'ancien texte du motif ; motif attendu avec le numéro métier. Les tests anti-double livraison sur l'ancien motif sont **conservés sans modification** et passent |

Les modifications antérieures des trois lots sont préservées : seuls les trois points ci-dessus du contrôleur des demandes et les bornes des formulaires ont été complétés.

## 4. Tests

### 4.1 Tests ciblés

**`CorrectifsFinauxTest`** : 11 tests ; **`CorrectifsFinauxTransactionsTest`** : 2 tests (transactions validées et processus séparé).

| Décision | Scénarios | Test |
|---|---|---|
| D1 | 1, 2, 7, 8, 9 | `test_d1_1_2_7_8_9_…` |
| D1 | 3 à 6 (validation, rejet, modification, livraison par identifiant numérique : 404, rien d'exécuté, aucun journal) | `test_d1_3_4_5_6_…` |
| D2 | 10, 11, 15 (origine, référence, motif lisible, anti-double livraison nouveau et ancien format) | `test_d2_10_11_15_…` |
| D2 | 12, 13, 14 (archivage, mouvement consultable, suppression physique refusée) | `test_d2_12_13_14_…` |
| D2 | 16 (réception de commande, mise au rebut, 5 cas d'intégrité refusés, origine non modifiable) | `test_d2_16_…` |
| D2 | 17 (retour arrière, 7 mouvements historiques, ré-application : 2 origines établies, 5 laissées vides, motifs intacts) | `test_d2_17_…` |
| D3 | 18 à 21 (inférieur et égal acceptés, supérieur refusé, requête directe, borne `max` du formulaire) | `test_d3_18_19_20_21_…` |
| D3 | 22 (une autre connexion verrouille l'article et ramène le stock de 7 à 3 : l'attribution attend environ 1,5 s puis refuse 5) | `test_d3_22_…` |
| D3 | 23, 24 (valeur conservée au-delà du stock acceptée ; modification contrôlée ; livraison tout ou rien) | `test_d3_23_24_…` |
| D4 | 25 à 32 | `test_d4_25_a_32_…` |
| D5 | 33 à 36 (texte extrait des 4 PDF : numéro présent pour chaque demande attendue, aucun « N° {id} ») | `test_d5_33_34_35_36_…` |
| D5 | 37 (25 demandes, libellés longs : tous les numéros présents, jamais coupés) | `test_d5_37_…` |
| D5 | 38 (accès aux PDF inchangés : demandeur 403, invité vers la connexion) | `test_d5_38_…` |

Résultat : **13 sur 13 réussis**, sur MariaDB et sur MySQL 8.

### 4.2 Régression complète

| Campagne | MariaDB | MySQL 8 |
|---|---|---|
| Ordre normal | **789 réussis sur 791** | **789 réussis sur 791** |
| Ordre aléatoire | **789 réussis sur 791** | **789 réussis sur 791** |

**Comparaison :** avant cette mission, 776 réussis sur 778. Les 13 tests ajoutés passent, et seuls les **deux échecs historiques** subsistent, identifiés séparément et non modifiés :
- `AuthenticationTest::test_users_can_logout` ;
- `ExampleTest` (page d'accueil en 404).

**Aucune nouvelle régression.**

### 4.3 Ordre aléatoire

Même résultat sur les deux moteurs : 789 réussis sur 791, seuls les deux échecs historiques. Aucune dépendance à l'ordre d'exécution.

## 5. Anomalies restantes (hors périmètre, non corrigées)

1. `GET /departements/{id}/services` : méthode de contrôleur inexistante, erreur 500 dès le commit de départ.
2. Onglets « Rejetées » des listes de validation : toujours vides, car ils filtrent sur d'anciens statuts.
3. Les deux échecs de tests historiques.
4. Une suppression **en SQL direct** d'une demande (hors application) n'est pas bloquée par la garde du modèle. Une protection en base (déclencheur) est possible, mais n'a pas été ajoutée : elle dépend des privilèges du serveur de production. Décision à prendre.

## 6. État Git

- **Branche :** `feature/evolution-module-demandes`, HEAD `97c9a56`, **aucun commit**.
- **Arbre de travail :** 82 entrées dans `git status` (73 avant cette mission) :
  - 62 fichiers suivis modifiés (`git diff --stat` : 1 144 insertions, 542 suppressions) ;
  - 20 entrées non suivies : dossiers `app/Demandes/`, `app/Stock/`, `app/Support/`, `app/Models/Concerns/`, `app/Http/Controllers/Concerns/` et `tests/Feature/Evolution/`, le modèle `HistoriqueDemande`, les 6 migrations, les 2 audits, les 4 rapports des lots et ce rapport.
- **Branches non modifiées :** `main` (`123d6c1`), `develop` (`5d0aaf4`), `consolidation-regles-metier` (`459e972`), `feature/consultant-regles-acces` (`97c9a56`, locale et distante).
- **Fichiers d'audit conservés.**
- **Aucun commit, push, merge, Pull Request ni déploiement.** Les rappels automatiques de l'environnement n'ont pas été suivis.

## 7. Mise à jour (30/11/2026)

- **Anomalie 4 du § 5 traitée :** déclencheurs en base `demandes_interdire_suppression_si_mouvements` et `mouvements_origine_immuable`, dont la présence réelle se vérifie avec `gestok:verifier-protections-base`. Voir `docs/RAPPORT_ANOMALIES_ET_TABLEAUX_DE_BORD.md`.
- **Anomalies 1 et 2 du § 5 également traitées.**


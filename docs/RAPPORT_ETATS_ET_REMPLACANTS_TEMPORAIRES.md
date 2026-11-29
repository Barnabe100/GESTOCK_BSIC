# GESTOK : états sans données et recherche dans les listes des remplaçants temporaires

**Date :** 28/11/2026

**Branche :** `feature/consultant-regles-acces`, depuis `7312ce9`

**Environnement :** local uniquement.
- `gestok_test` sous MariaDB 10.11.14 et MySQL 8.0.46 ;
- un jeu de données fictif ;
- l'application servie localement, testée dans Chromium.

**Aucun accès à la production. Aucun push, merge, déploiement ni Pull Request.**

---

## 1. Causes exactes

### 1.1 États sans données

L'écran « États » propose sept états, chacun en PDF et en Excel :

| Famille | États |
|---|---|
| Demandes | Demandes par agence, demandes par département |
| Stocks | Stocks en quantité, stocks valorisés, entrées, sorties, stock final |

Le défaut a été reproduit localement, dans Chromium, sur une période sans données (janvier 2020).

| Cause | Constat |
|---|---|
| **1. Aucun contrôle côté serveur de l'absence de données** | Les contrôleurs (`EtatMouvementStockController`, `EtatStockController`, `EtatDemandeController`) généraient toujours le fichier. Le PDF renvoyé (HTTP 200, `application/pdf`) ne contenait qu'une ligne « AUCUNE DONNÉE DISPONIBLE POUR LA PÉRIODE SÉLECTIONNÉE », sous l'en-tête d'un rapport normal : un **état vide présenté comme un rapport valide**. L'Excel était téléchargé de la même façon. |
| **2. Ouverture du PDF dans un nouvel onglet** | Les boutons PDF ouvrent un nouvel onglet (`target="_blank"` ou `window.open`), et le serveur envoie le PDF en affichage intégré (`Content-Disposition: inline`). Quand le navigateur n'affiche pas le PDF dans l'onglet (lecteur PDF désactivé, téléchargement automatique des PDF, navigateur sans lecteur intégré), l'onglet reste **vide, avec seulement l'adresse du site**. C'est ce qu'on observe dans Chromium sans lecteur PDF : onglet blanc, sans page HTML. |
| **3. Critères invalides sans explication** | `$request->validate()` renvoyait vers la « page précédente ». Dans le nouvel onglet, c'était l'écran des états, qui **n'affichait pas les erreurs** : l'utilisateur voyait une page du site sans aucun message. |

**Pourquoi rien ne distinguait les cas.** Rien ne séparait l'absence de données d'une erreur technique. Une exception donnait la page d'erreur générique « Server Error » dans le nouvel onglet.

### 1.2 Listes des remplaçants temporaires

Sur la page `users/interims.blade.php`, les champs « Entité concernée » et « Remplaçant » étaient de simples `<select>` HTML, sans recherche. Pourtant, Select2 4.1.0 est déjà livré avec l'application (`public/assets/js/select2.min.js` et `public/assets/css/select2.min.css`, chargés sur toutes les pages par le gabarit). Il est déjà utilisé sur une dizaine de formulaires, dont les fenêtres des états.

## 2. Fichiers modifiés

| Fichier | Nature |
|---|---|
| `app/Http/Controllers/Etats/GenereEtats.php` | **Nouveau** : trait commun de génération (critères, absence de données, erreur technique, pied de page PDF, stock initial pertinent) |
| `app/Http/Controllers/Etats/MessagesEtats.php` | **Nouveau** : messages et correspondance état / fenêtre / champs |
| `app/Http/Controllers/Etats/EtatMouvementStockController.php` | Entrées, sorties, stock final : PDF et Excel |
| `app/Http/Controllers/EtatStockController.php` | Stocks en quantité et valorisés : PDF et Excel |
| `app/Http/Controllers/Etats/EtatDemandeController.php` | Demandes par agence et par département : PDF et Excel ; `index` (retour à l'écran) |
| `resources/views/etats/index.blade.php` | Message, erreurs, réouverture de la fenêtre de l'état avec les critères |
| `resources/views/users/interims.blade.php` | Identifiants des deux listes, recherche Select2 |
| `tests/Feature/Etats/EtatsSansDonneesTest.php` | **Nouveau**, 11 tests |
| `tests/Feature/Interims/RechercheRemplacantsTest.php` | **Nouveau**, 6 tests |
| `tests/Feature/Etats/StockInitialPertinentTest.php` | **Nouveau** (finalisation), 7 tests |

Les **calculs** des états sont repris à l'identique (`getEtatEntrees`, `getEtatSorties`, `getEtatStockFinal`, `getEtatStock`, `getEtatStockValorise`), sauf une ligne par calcul de stock : la lecture du stock initial, qui ne le compte plus avant la création de l'article (finalisation, § 3.3). Ne sont pas modifiés : les vues PDF, les exports Excel, les routes, les droits, et le service et le contrôleur des intérims.

## 3. Solutions techniques retenues

### 3.1 États : correction côté serveur

Chaque action PDF ou Excel suit désormais le même parcours (`GenereEtats::criteresEtat` puis `produireEtat`).

1. **Validation des critères.**
   - Dates obligatoires et valides.
   - Nouvelle règle : **date de fin égale ou postérieure à la date de début**.
   - Filtres optionnels vérifiés (`agence_id`, `departement_id`, `article_id` doivent exister).
   - En cas d'erreur, retour à **l'écran des états**, qui affiche maintenant les erreurs, et non plus à la « page précédente ».
2. **Calcul des données, une seule fois.** Les demandes utilisent une requête extraite (`requeteDemandesParAgence`, `requeteDemandesParDepartement`), identique à celle des exports Excel.
3. **Absence de données.** **Aucun fichier n'est produit.** Retour à l'écran des états avec le message demandé :
   > « Aucune donnée disponible pour la période sélectionnée. Veuillez modifier les dates ou les critères de recherche, puis réessayer. »

   **Mise à jour (29/11/2026, lot visionneuse PDF, commit `d8f83ec`) :** ce texte, valable à la date de ce rapport, a été harmonisé pour tous les états. Le message actuel est :
   > « Aucune donnée disponible pour la période et les critères sélectionnés. Veuillez modifier vos critères et réessayer. »

   Voir `docs/RAPPORT_VISIONNEUSE_PDF_GESTOK.md`, § 5.
4. **Données présentes.** Génération **inchangée** : même vue, mêmes données, même pied de page, même nom de fichier.
5. **Erreur technique** (toute exception, y compris pendant le rendu du PDF ou de l'Excel). Elle est **journalisée** (`report()`), puis l'utilisateur revient à l'écran des états avec un message distinct :
   > « Une erreur technique est survenue pendant la génération de l'état. Veuillez réessayer ; si le problème persiste, contactez l'administrateur. »

   Aucun détail technique n'est montré.

**Définition de l'« absence de données », par état :**

| État | Considéré sans données quand |
|---|---|
| Entrées, sorties | Aucune ligne |
| Demandes par agence, par département | Aucune demande livrée et clôturée dans la période (et pour le filtre choisi) |
| Stocks en quantité, valorisés, stock final | Toutes les lignes sont à zéro (stock initial pertinent, entrées, sorties, stock final). Un état de stock reste un rapport valide quand un stock existe, même sans mouvement dans la période. Le stock initial n'est compté que s'il existait à la date de référence (§ 3.3). |

**Retour à l'écran de sélection.** La redirection vise `/etats?etat=…&date_debut=…&date_fin=…` et, le cas échéant, le filtre. L'écran des états :
- affiche le message (`alert alert-warning`) ou les erreurs (`alert alert-danger`) ;
- **rouvre la fenêtre de l'état concerné** avec les dates et le filtre saisis, et y reprend le message.

L'utilisateur modifie sa période et relance directement. Pour un PDF, ce retour s'affiche dans l'onglet ouvert par le bouton, à la place de l'onglet vide.

**Sécurité de ce retour :**
- seuls les sept identifiants d'état connus sont acceptés ;
- les critères sont réinjectés en JSON échappé (`@json`) et en texte (`textContent`) ;
- un test vérifie l'absence d'injection de script.

### 3.2 Remplaçants temporaires : recherche dans les listes

- **Bibliothèque :** Select2, **déjà présente** dans le projet (même version, mêmes fichiers). **Aucune dépendance ajoutée.**
- **Réglages :** ceux des autres écrans (`placeholder: 'Sélectionner ...'`, `allowClear: true`, `width: '100%'`). Le style global existant de la hauteur des champs Select2 s'applique.
- **Recherche intégrée à la liste**, avec le curseur placé directement dans le champ de recherche à l'ouverture.
- **Filtrage instantané** pendant la saisie, sans rechargement de la page.
- **Règle de correspondance :** chaque mot saisi doit figurer dans le libellé, **dans n'importe quel ordre** et **sans tenir compte des accents ni de la casse**.
  - « awa ouedraogo » trouve « OUEDRAOGO Awa » ;
  - « eric » trouve « KABORE Éric » ;
  - le nom d'entité est aussi cherchable : « awa ouahigouya ».
- **Homonymes distingués :** le libellé existant de chaque remplaçant indique déjà son entité (« Nom Prénom — Agence / Département »).
- **Aucun résultat :** message en français, « Aucun résultat ne correspond à votre recherche. »
- **Effacer :** la recherche se modifie librement ; la croix efface la sélection.
- **Clavier et souris :** flèches, Entrée, Échap, saisie directe, clic.
- **Aucun élargissement :** les options restent celles calculées par le serveur (`superieur = 1`, rôle Supérieur, compte actif et non bloqué). La recherche ne fait que filtrer l'affichage.
- **Contrôles serveur inchangés :** `InterimValidationController::store` et `GestionInterims::designer`. Les règles de période, de révocation, d'historisation et de désignation ne sont pas modifiées.

Le script est déposé dans la pile `scripts` du gabarit, comme sur les autres pages. Il est protégé par `if (window.jQuery && jQuery.fn.select2)`. Le gabarit imprime la pile deux fois, dont une fois dans `<head>`, avant jQuery ; cette protection évite donc toute erreur supplémentaire dans la console.

### 3.3 Finalisation : états de stock sans mouvement et stock initial pertinent

**Décision métier appliquée (29/11/2026) :**
- un stock initial pertinent pour la période, ou des mouvements pertinents, suffisent à produire l'état ;
- sans l'un ni l'autre, le message d'absence de données s'affiche ;
- l'absence de mouvement n'est donc pas, à elle seule, une absence de données.

**Logique historique vérifiée.** Le stock initial est saisi sur la fiche de l'article :
- à la création, il vaut 0 ;
- il est ensuite renseigné dans la fenêtre « Stock paramétré », sans date propre, sans historique et sans mouvement associé.

Les trois calculs historiques (états en quantité, valorisé et stock final) l'ajoutaient **quelle que soit la date choisie**. Un état d'une période antérieure à l'existence de l'article affichait donc un stock qui n'existait pas encore.

Sur le jeu local, avant la correction :
- les périodes de janvier 2020 et d'octobre 2026 affichaient 10 unités pour des articles créés le 01/11/2026 ;
- un article créé le 20/11/2026 apparaissait avec son stock initial dès le 01/11.

**Correction minimale.** Une seule règle (`GenereEtats::stockInitialPertinent`), appliquée aux trois lignes qui lisaient `stock_initial` :
- `EtatStockController::getEtatStock` et `getEtatStockValorise` ;
- `EtatMouvementStockController::getEtatStockFinal`.

Le stock initial n'est compté que si l'article existait à la **date de référence**, c'est-à-dire la date de fin de la période ; le jour même de la création compte. Le contrôle d'absence de données déjà en place (toutes les lignes à zéro) applique alors exactement la règle demandée, sans autre modification. Les mouvements, le CMP, les états d'entrées et de sorties, les vues et les exports ne sont pas modifiés.

**Instantané comparé avant / après, sur le jeu local (8 périodes) :**

| Période | Avant | Après |
|---|---|---|
| Postérieure à la création des articles | — | Résultat **identique au chiffre près** |
| Antérieure à la création (janvier 2020, octobre 2026) | Stock initial affiché | Stock initial non compté ; l'état bascule vers le message, puisqu'il n'y a ni stock ni mouvement |
| Se terminant avant la création d'un article | Stock initial de cet article affiché | Stock initial de cet article retiré ; les autres articles sont inchangés |
| Toutes les périodes | — | Entrées et sorties identiques ; nombre de lignes identique (lignes entièrement à zéro conservées) |

**Limites :**
- La date de paramétrage du stock initial n'est pas conservée. La date de création de l'article est le **seul repère fiable** : c'est une borne basse sûre. Un stock initial saisi plusieurs jours après la création serait compté dès la création.
- Pour une période qui chevauche la création de l'article, le stock initial figure dans le stock de début de période, ce qui préserve l'égalité début + entrées − sorties = fin.
- Un article sans date de création connue garde l'ancien comportement : stock initial compté.

### 3.4 Lignes entièrement à zéro : comportement conservé

Conformément à la décision du 29/11/2026, le filtre existant des lignes entièrement à zéro **n'est pas corrigé**. Il est placé après l'ajout de la ligne dans `getEtatStock` et `getEtatStockValorise`, et reste donc sans effet. Les états en quantité et valorisés continuent d'afficher **tous les articles, y compris ceux entièrement à zéro** ; un test le verrouille. **Point restant à arbitrer ultérieurement** (§ 7).

## 4. Dépendances ajoutées

**Aucune.** Select2 4.1.0, jQuery 3.7.0, Bootstrap 5 et SweetAlert2 étaient déjà présents. Aucun paquet Composer ou npm n'a été ajouté.

## 5. Tests réalisés et résultats

### 5.1 Tests automatisés nouveaux (17 tests, réussis sur les deux moteurs)

**`EtatsSansDonneesTest` (11 tests)**

| Cas demandé | Test | Résultat |
|---|---|---|
| Période avec données | Les 7 états, en PDF (`%PDF`, `application/pdf`) et en Excel (pièce jointe `.xlsx`), plus les filtres agence et département | ✅ Génération inchangée |
| Période sans données | Les 7 états × 2 formats : aucun fichier, retour à l'écran avec le message et les critères ; filtre sans données, critère conservé | ✅ |
| Période avec seulement certaines données | Mai 2026 (entrée seule) : entrées et états de stock générés ; sorties et demandes avec le message. Juillet 2026 (aucun mouvement, stock existant) : états de stock générés ; entrées et sorties avec le message | ✅ |
| Critères invalides | Dates absentes, date de fin avant la date de début, date invalide, agence, département ou article inexistants : retour à l'écran avec les erreurs, sans le message « aucune donnée » | ✅ |
| Erreur technique | Panne simulée du moteur PDF et du moteur Excel : message d'erreur technique distinct, exception journalisée, aucun message « aucune donnée » | ✅ |
| Écran des états | Message affiché, fenêtre rouverte avec les critères ; page normale inchangée ; état inconnu ignoré ; injection de script neutralisée | ✅ |
| Droits | Le Consultant obtient le même message ; le Demandeur reste refusé (403) | ✅ |

**`RechercheRemplacantsTest` (6 tests)**

| Cas demandé | Test | Résultat |
|---|---|---|
| Recherche branchée | Identifiants des deux listes, initialisation Select2, message « aucun résultat », bibliothèque existante | ✅ |
| Entités et noms similaires | Libellés exacts des entités ; homonymes « OUEDRAOGO Awa » distingués par leur agence | ✅ |
| Aucun élargissement | Exclus de la liste : comptes bloqués, désactivés, avec indicateur sans rôle, avec rôle sans indicateur, simples demandeurs | ✅ |
| Sélection d'un remplaçant autorisé | Désignation enregistrée, puis visible dans le tableau (« En vigueur ») | ✅ |
| Rejet serveur d'un non-autorisé | Bloqué ou demandeur envoyé hors liste : refusé ; même entité : refusé ; compte ou entité forgés : erreur de validation ; aucune désignation créée | ✅ |
| Autres opérations | Choix conservés après un refus ; révocation ; accès réservé à la gestion des comptes | ✅ |

**`StockInitialPertinentTest` (7 tests, finalisation)**

| Cas demandé | Test | Résultat |
|---|---|---|
| Stock initial sans mouvement | Avril 2026 : état produit, stock 7 en début et en fin (quantité, valorisé, final) ; entrées et sorties avec le message | ✅ |
| Mouvements | Mai 2026 : entrée de 4, état produit | ✅ |
| Ni stock initial ni mouvement | Février 2026 : message pour les trois états de stock | ✅ |
| Période antérieure à la constitution du stock initial | Décembre 2025 : message (auparavant, stock initial affiché). Février 2026 avec un autre mouvement : l'article créé le 01/03 figure à 0, sans son stock initial | ✅ |
| Date de référence le jour de la création | Le 01/03/2026 : compté ; le 28/02/2026 : non compté | ✅ |
| Lignes entièrement à zéro conservées | Quantité et valorisé : tous les articles listés, ligne « Gomme » à 0 | ✅ |
| Excel | Même règle qu'en PDF | ✅ |

### 5.2 Vérifications dans le navigateur (Chromium, local)

**États, période sans données (janvier 2020).**
- **Avant :** 7 PDF générés « vides » (onglet blanc) et 7 Excel téléchargés.
- **Après**, pour les demandes, les entrées et les sorties : chaque bouton PDF ou Excel ramène à l'écran des états, avec le message et la fenêtre rouverte, dates conservées.
- Les trois états de stock sont encore générés pour janvier 2020 : le jeu de données attribue un stock initial non nul, compté quelle que soit la date (voir § 7).

**États, période avec données (novembre 2026).** Les 7 états × 2 formats sont générés, comme avant.

**Remplaçants temporaires :**

| Saisie | Résultat |
|---|---|
| Ouverture de la liste | Curseur directement dans la recherche (13 entités proposées) |
| « koud » | AGENCE KOUDOUGOU |
| « zzz » | « Aucun résultat ne correspond à votre recherche. » |
| Recherche effacée | Les 13 entités reviennent |
| « comptab » puis Entrée | Département Comptabilité (siège) sélectionné au clavier |
| « awa ouedraogo » | Les deux homonymes, chacun avec son agence |
| « OUEDRAOGO Aminata » | Une seule personne |
| « eric » | KABORE Éric |
| « bloqué » (compte bloqué, non autorisé) | Aucun résultat |
| « ouahigouya » | Recherche par entité |
| Flèche, Entrée | Sélection au clavier |
| Croix | Sélection effacée |
| Même entité (Comptabilité / KABORE Éric) | Refus serveur affiché, choix conservés |
| Koudougou + OUEDRAOGO Awa (Ouahigouya) | « Remplaçant temporaire désigné. », ligne « En vigueur » dans le tableau |

## 6. Contrôles de non-régression

### 6.1 Suite complète

| Exécution | MariaDB 10.11 | MySQL 8.0 |
|---|---|---|
| Ordre normal | **716 tests : 714 réussis**, 2 échecs historiques | **716 tests : 714 réussis**, 2 échecs historiques |
| Ordre aléatoire (graine 20261129) | 716 : 714 réussis, 2 échecs historiques | 716 : 714 réussis, 2 échecs historiques |
| Assertions | 3 731 | 3 731 |

Avant la finalisation (commit `f2b920a`), la suite donnait 709 tests, dont 707 réussis, sur les deux moteurs et dans les deux ordres.

**Échecs historiques** (identiques à la référence) :
- `AuthenticationTest::test_users_can_logout` ;
- `ExampleTest::test_the_application_returns_a_successful_response`.

**Référence avant la mission :** 692 tests, dont 690 réussis. **+24 nouveaux tests** (17, puis 7 pour la finalisation). **Aucun nouveau test en échec. Aucun test existant modifié.** Le test existant des 22 routes d'états (`A2A3EtatsMouvementsTest`) reste vert sans modification.

### 6.2 Comparaison visuelle avant / après

Les captures sont faites dans Chromium (1366 × 768, page entière), avec les mêmes données, les vues d'origine puis les nouvelles.

| Page | Résultat |
|---|---|
| Tableau de bord (Admin, Gestionnaire), Utilisateurs, Mes demandes | **Identiques au pixel près** |
| Écran des états | **Identique au pixel près** |
| Fenêtres des états (stock, entrées, sorties, demandes par agence) | **Identiques au pixel près** |
| Remplaçants temporaires | Seule la zone des deux listes change : elles prennent l'apparence Select2, celle des autres listes avec recherche de l'application (texte « Sélectionner ... », flèche, croix). Hauteur de page, couleurs, typographie, espacements, alignements, disposition, tableau et boutons inchangés. |

Le message d'absence de données et la fenêtre rouverte n'apparaissent qu'au retour d'une génération sans données. Ils utilisent les classes Bootstrap déjà employées dans l'application (`alert alert-warning`, `alert alert-danger`).

**Aucune refonte graphique.**

## 7. Points à valider

1. **États de stock et stock initial : traité** (décision du 29/11/2026, § 3.3). Reste ouverte une question de données : faut-il conserver à l'avenir la **date de paramétrage du stock initial** ? Il faudrait alors une colonne dédiée, donc une migration, ce qui n'est pas dans le périmètre. Elle remplacerait la date de création de l'article comme repère.
2. **Lignes à zéro des états de stock en quantité et valorisés : à arbitrer ultérieurement** (décision du 29/11/2026). Le filtre existant des lignes entièrement à zéro est placé **après** l'ajout de la ligne : il est sans effet, et ces lignes figurent dans l'état. Le comportement est conservé à l'identique et verrouillé par un test.
3. **Nouvelle règle de critères.** Une date de fin antérieure à la date de début est désormais refusée avec un message. Auparavant, elle produisait un état vide.
4. **Deux onglets pour le PDF.** Quand un PDF est demandé sans données, l'onglet ouvert affiche l'écran des états avec le message ; l'onglet d'origine reste ouvert. C'est voulu : correction côté serveur, sans contrôle préalable en JavaScript.
5. **États hors menu.** Les routes « demandes validées », « par service » et « stock par article » existent mais ne figurent plus dans le menu ; elles n'ont pas de critères de période. Elles ne sont pas modifiées. L'anomalie N-06 (erreur 500 de « demandes validées ») reste hors périmètre.

## 8. Captures

Les captures sont conservées hors dépôt, dans l'espace de travail de la session :
- reproduction avant correction ;
- écran des états après une génération sans données ;
- recherche des entités et des remplaçants ;
- refus serveur et enregistrement ;
- comparaisons avant / après.

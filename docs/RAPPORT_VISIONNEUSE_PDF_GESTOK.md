# GESTOK : visionneuse PDF centralisée

**Date :** 29/11/2026

**Branche :** `feature/consultant-regles-acces`, depuis `4246415`

**Environnement :** local uniquement.
- Base `gestok_test` sous MariaDB 10.11.14 et MySQL 8.0.46 ;
- jeu de données fictif ;
- application servie localement.

**Aucun accès à la production. Aucun push, merge, déploiement ni Pull Request.**

---

## 1. Inventaire exhaustif des générateurs PDF

### 1.1 Méthode

J'ai recherché dans `app/`, `routes/`, `resources/views/` et `public/assets/js/` :
- les appels aux bibliothèques PDF (`Pdf::`, `loadView`, `stream`, `download`, jsPDF, html2pdf, pdfmake…) ;
- les routes contenant `pdf` ;
- les ouvertures d'onglet (`target="_blank"`, `window.open`) ;
- les impressions (`window.print`, boutons « Imprimer ») ;
- les téléversements et documents stockés (`Storage`, `->store`, `mimes:pdf`, fichiers `.pdf` publics).

### 1.2 Résultat

**Tous les PDF de GESTOK sont produits par le module États**, avec une seule bibliothèque : DomPDF (`barryvdh/laravel-dompdf` ^3.1). Il y en a **10 en tout**.

| Module | Bibliothèque | Constat |
|---|---|---|
| Demandes, commandes, articles, comptes, structures | — | Seulement des exports Excel et CSV, inchangés |
| Tous modules | — | Aucun PDF téléversé ou stocké, aucune impression HTML, aucune génération PDF en JavaScript |
| Documents administratifs | — | Aucun document PDF |

**Autorisation commune aux 10 routes :** middleware `auth` et `can:voir-etats`. Le droit `voir-etats` est accordé :
- par rôle : Gestionnaire et ValidateurDemande ;
- par permission : `voir-etats` (SuperAdmin) et `consulter-etats` (Consultant).

Toutes les routes sont en `GET`, sauf « par département », en `GET` ou `POST`.

| N° | Document | Contrôleur et méthode | Route (nom) | Vue PDF | Accès dans l'interface | Ouverture avant la mission |
|---|---|---|---|---|---|---|
| 1 | État des stocks en quantité | `EtatStockController@exportPdf` | `etats.stocks.pdf` | `etats/stocks/etat_periode` | Écran États, fenêtre « Etat des stocks » | Formulaire `GET`, `target="_blank"` (nouvel onglet) |
| 2 | État valorisé des stocks | `EtatStockController@exportPdfValorise` | `etats.stocks_valorises.pdf` | `etats/stocks/etat_valorise` | Écran États | Formulaire, nouvel onglet |
| 3 | Entrées de stock | `EtatMouvementStockController@exportPdfEntrees` | `etats.entrees_stock.pdf` | `etats/stocks/entrees_stock` | Écran États | Formulaire, nouvel onglet |
| 4 | Sorties de stock | `EtatMouvementStockController@exportPdfSorties` | `etats.sorties_stock.pdf` | `etats/stocks/sorties_stock` | Écran États | Formulaire, nouvel onglet |
| 5 | Stock final | `EtatMouvementStockController@exportPdfStockFinal` | `etats.stock_final.pdf` | `etats/stocks/stock_final` | Écran États | Formulaire, nouvel onglet |
| 6 | Demandes par agence | `EtatDemandeController@demandesParAgencePdf` | `etats.demandes.par_agence.pdf` | `etats/demandes/demandes_par_agence` | Écran États | JavaScript `window.open(…, '_blank')` |
| 7 | Demandes par département | `EtatDemandeController@demandesParDepartementPdf` | `etats.demandes.par_departement.pdf` | `etats/demandes/demandes_par_departement` | Écran États | JavaScript `window.open(…, '_blank')` |
| 8 | Demandes par service | `EtatDemandeController@demandesParServicePdf` | `etats.demandes.par_service.pdf` | `etats/demandes/demandes_par_service` | **Aucun** (entrée de menu en commentaire) | Lien `target="_blank"` en commentaire |
| 9 | Stock par article | `EtatArticleController@stockParArticlePdf` | `etats.articles.stock_par_article.pdf` | `etats/articles/stock_par_article` | **Aucun** (menu « articles » en commentaire) | Lien `target="_blank"` en commentaire |
| 10 | Demandes validées | `EtatDemandeController@demandesValideesPdf` | `etats.demandes.validees.pdf` | `etats/demandes/demandes_validees` | **Aucun** (entrée en commentaire) | Lien en commentaire ; **erreur 500 existante (N-06)** |

**Fichiers de vues inutilisés**, non inclus par aucune page et non modifiés :
- `etats/partials/demandes.blade.php`, `etats/partials/articles.blade.php` ;
- `etats/scripts/demandes.blade.php` ;
- `etats/articles/menu.blade.php`, `etats/commandes/menu.blade.php` ;
- `etats/index.blade copy.php`, `etats/modals/sorties-stock.blade copy.php`.

**Cause de N-06.** La requête existante filtre sur `demandes.validation`, colonne qui n'existe pas (`SQLSTATE 42S22`). La corriger serait une modification métier ; elle n'est pas faite (§ 7).

## 2. Mécanismes précédemment utilisés

| Étape | Avant la mission |
|---|---|
| Génération | `Pdf::loadView()`, pied de page dessiné par le canevas DomPDF, puis `->stream()` : affichage intégré (`Content-Disposition: inline`) |
| Ouverture | Nouvel onglet, avec le lecteur PDF propre à chaque navigateur. Sans lecteur intégré (Chromium sans visionneuse, PDF réglé en téléchargement), l'onglet restait blanc |
| En-têtes de cache | Ceux de Laravel par défaut, sans interdiction explicite de mise en cache du document |
| Absence de données, critères invalides, erreur technique | Mission précédente : retour à l'écran des États avec message (redirection dans le nouvel onglet) |

## 3. Technologie retenue et justification

**PDF.js (Mozilla), `pdfjs-dist` 4.10.38, build « legacy ».**

| Critère | Constat |
|---|---|
| Présence préalable | Absent du projet ; aucune autre bibliothèque de rendu PDF côté navigateur |
| Compatibilité Laravel 10 et frontal | Le frontal charge ses bibliothèques depuis `public/assets` (jQuery 3.7.0, Bootstrap 5.2.3, Select2, SweetAlert2), sans compilation. PDF.js est fourni de la même manière, chargé à la demande par `import()`, sans Vite ni étape de construction |
| Indépendance vis-à-vis des lecteurs natifs | Le rendu (canevas), les commandes, l'impression et le téléchargement sont pilotés par GESTOK. Aucun `<iframe>` ou `<embed>` vers le lecteur du navigateur |
| Version | 4.10.38 : dernière de la branche 4, stable, publiée en janvier 2025. Elle corrige la faille CVE-2024-4367 (corrigée depuis la 4.2.67) ; la visionneuse fixe en plus `isEvalSupported: false` |
| Build « legacy » | Prévu par Mozilla pour un éventail de navigateurs plus large, dont des Safari plus anciens |
| Licence | Apache-2.0 (fichier `LICENSE` joint) ; polices standard sous licences Foxit et Liberation |
| Intégrité | Archive npm vérifiée (SHA-256 `1011b385…1ce0`) ; empreintes des fichiers dans `public/assets/pdfjs/LISEZMOI-GESTOK.md` |
| Concurrence | Une seule bibliothèque de rendu côté navigateur. DomPDF reste le seul générateur côté serveur |

**Renommage `.mjs` en `.js`.** Ce sont des modules JavaScript ; certains serveurs ne déclarent pas le type MIME des fichiers `.mjs`, ce qui bloquerait leur chargement. Le contenu n'est pas modifié.

## 4. Architecture

```
Écran (formulaire ou lien data-visionneuse-pdf, ou GestokPdf.ouvrir)
   │  fetch GET, même origine, session de l'utilisateur, cache: no-store
   │  en-têtes : Accept JSON puis PDF, X-Requested-With, X-Visionneuse-Pdf: 1
   ▼
Route existante (auth + can:voir-etats, inchangés)
   ▼
Contrôleur de l'état → GenereEtats::criteresEtat / produireEtat (une seule requête)
   ├─ critères invalides ─────► 422 JSON {statut: criteres_invalides, message, erreurs}
   ├─ aucune donnée ──────────► 422 JSON {statut: aucune_donnee, message}
   ├─ erreur technique ───────► journal + 500 JSON {statut: erreur_technique, message}
   └─ données ────────────────► ReponsePdf::document() : PDF, inline (ou pièce jointe si
                                ?telecharger=1), Cache-Control no-store, nosniff
   ▼
Visionneuse (partials/public/visionneuse-pdf.blade.php, PDF.js)
   ├─ PDF reçu ─► grande fenêtre modale, rendu PDF.js
   └─ refus ────► message sur la page d'origine (dans la fenêtre des critères), sans visionneuse
```

**Côté serveur :**
- `App\Pdf\ReponsePdf` est **commun à tous les modules** : réponse PDF (affichage ou téléchargement), en-têtes anti-cache, détection de la visionneuse, refus en JSON.
- Le trait `GenereEtats` existant (critères, absence de données, erreur technique) rend désormais les refus en JSON quand la demande vient de la visionneuse, et garde la redirection pour les autres. La vérification et la génération restent **une seule requête** : les données calculées pour savoir si l'état est vide servent directement à la génération.
- Les trois PDF hors menu passent par le même parcours. Leurs requêtes métier sont inchangées.

**Côté navigateur :**
- La vue partielle `partials/public/visionneuse-pdf.blade.php` est **incluse une seule fois** dans le gabarit commun `includes/master`. Elle contient la fenêtre, la barre de commandes, le style et le script.
- PDF.js n'est chargé qu'à la première ouverture d'un document, donc sans coût sur les autres pages.

**Fonctionnalités** (toutes vérifiées dans Chromium, § 9) :

| Fonction | Mise en œuvre |
|---|---|
| Affichage | Rendu PDF.js sur canevas, à la résolution de l'écran (`devicePixelRatio`) |
| Pages | Boutons précédente et suivante, saisie du numéro, « n / total » |
| Zoom | Zoom avant ×1,25, zoom arrière ×0,8 (de 25 % à 400 %), paliers de 50 % à 300 % |
| Ajustement | À la largeur (par défaut), à la page |
| Impression | Pages rendues par PDF.js à 150 ppp dans un cadre caché, puis impression : indépendante du lecteur du navigateur |
| Téléchargement | Fichier déjà reçu, avec le nom donné par le serveur, **sans nouvelle génération** ; ou téléchargement direct par le serveur (`?telecharger=1`, `GestokPdf.telecharger(url)`) |
| Plein écran | API Fullscreen (avec la variante préfixée `webkit`) ; sinon repli sur un affichage plein écran de la fenêtre |
| Fermeture | Croix, bouton « Fermer », touche Échap. La fenêtre d'origine (critères) est rouverte avec ses valeurs |
| Chargement | Indicateur avec pourcentage pendant le téléchargement, puis indicateur d'ouverture ; bouton déclencheur désactivé pendant le chargement |
| Erreurs | Messages clairs : aucune donnée, critères, erreur technique, session expirée, accès refusé, document introuvable, document illisible, échec réseau |
| Volumineux | Une seule page rendue à la fois ; rendu en cours annulé quand on change de page. Testé avec 66 pages |
| Clavier | ← → (pages), Page précédente / suivante (pages en fin de défilement), Début / Fin, + / − (zoom), Ctrl+P (impression), Échap (fermeture) |
| Écrans | Fenêtre à 90 % de la largeur et 88 % de la hauteur sur ordinateur ; plein écran sous 768 px (`modal-fullscreen-md-down`) ; barre d'outils repliable |

**Identité visuelle.** Uniquement des composants et classes existants :
- fenêtre Bootstrap avec en-tête `bg-primary text-white`, comme les fenêtres des états ;
- boutons `btn-primary` (Imprimer), `btn-success` (Télécharger), `btn-secondary` (Fermer), `btn-light` ;
- `form-control-sm`, `form-select-sm`, `spinner-border`, `alert` ;
- icônes Font Awesome ;
- fond de zone `#edf4f4`, la couleur de fond de l'application.

**Fenêtres empilées.** Bootstrap 5.2.3 ne les gère pas. La fenêtre des critères est donc masquée pendant la consultation, puis rouverte à la fermeture, avec ses valeurs restaurées. Le script existant des états vide ces champs à chaque fermeture ; il n'est pas modifié.

## 5. Fichiers créés et modifiés

| Fichier | Nature |
|---|---|
| `app/Pdf/ReponsePdf.php` | **Créé** : réponse PDF commune (affichage ou téléchargement, aucun cache, refus en JSON) |
| `resources/views/partials/public/visionneuse-pdf.blade.php` | **Créé** : composant central (fenêtre, commandes, script, API `GestokPdf`) |
| `public/assets/pdfjs/` | **Créé** : `pdf.min.js`, `pdf.worker.min.js`, `standard_fonts/`, `LICENSE`, `LISEZMOI-GESTOK.md` |
| `tests/Feature/Visionneuse/VisionneusePdfTest.php` | **Créé** : 13 tests |
| `resources/views/includes/master.blade.php` | Inclusion du composant (une ligne) |
| `app/Http/Controllers/Etats/GenereEtats.php` | Refus en JSON pour la visionneuse ; PDF servi par `ReponsePdf` ; retour sans état précis |
| `app/Http/Controllers/Etats/MessagesEtats.php` | Message d'absence de données harmonisé (texte recommandé) ; message des critères invalides |
| `app/Http/Controllers/Etats/EtatDemandeController.php` | « Demandes validées » et « par service » passent par le parcours commun (requêtes inchangées) |
| `app/Http/Controllers/Etats/EtatArticleController.php` | « Stock par article » passe par le parcours commun (requête inchangée) |
| `resources/views/etats/modals/*.blade.php` (7 fichiers) | Les 5 formulaires PDF reçoivent `data-visionneuse-pdf` ; les 2 fonctions des demandes appellent `GestokPdf.ouvrir` (repli : `window.open` si la visionneuse est indisponible) |

**Non modifiés :**
- calculs, requêtes métier, vues PDF, exports Excel ;
- routes, droits, politiques ;
- règle du stock initial pertinent, lignes à zéro ;
- remplacements temporaires, circuits de validation, règles du Consultant.

**Message harmonisé.** Le texte d'absence de données devient celui de cette mission : « Aucune donnée disponible pour la période et les critères sélectionnés. Veuillez modifier vos critères et réessayer. » Il s'applique à tous les états, avec ou sans visionneuse.

## 6. Modules intégrés

| Document | Intégration |
|---|---|
| 1 à 5 : états de stock et de mouvements | Ouverture dans la visionneuse depuis l'écran États ; refus dans la fenêtre des critères |
| 6 et 7 : demandes par agence et par département | Idem |
| 8 et 9 : demandes par service, stock par article | Parcours serveur commun (refus, anti-cache, téléchargement). Ouverture possible par `GestokPdf.ouvrir(…)` (vérifiée). **Pas de bouton** : voir § 7 |
| 10 : demandes validées | Parcours commun. L'anomalie N-06 est maintenant rendue comme une **erreur technique propre** (message et journal), au lieu d'une page d'erreur 500 |
| Excel (7 états) | Inchangés : téléchargement direct |

**Comportement uniforme :**

| Action | Comportement |
|---|---|
| Consulter (bouton PDF) | Visionneuse intégrée, sans quitter l'écran ni ouvrir d'onglet |
| Télécharger | Bouton de la visionneuse (fichier déjà reçu), ou `GestokPdf.telecharger(url)` (pièce jointe serveur) |
| Imprimer | Bouton de la visionneuse ; `GestokPdf.imprimer(url)` ou l'attribut `data-visionneuse-imprimer` ouvrent puis impriment |
| Fermer | Retour à l'écran d'origine, fenêtre des critères rouverte avec ses valeurs |
| JavaScript désactivé | Fonctionnement antérieur conservé (formulaire vers un nouvel onglet, refus par redirection) |

## 7. PDF non intégrés dans l'interface et raisons

| Document | Raison | Arbitrage demandé |
|---|---|---|
| 8. Demandes par service | Entrée de menu en commentaire dans le code existant. La réactiver serait un ajout fonctionnel | Réactiver une entrée de menu ? |
| 9. Stock par article | Menu « articles » en commentaire dans l'écran États | Idem |
| 10. Demandes validées | Entrée en commentaire, et anomalie N-06 (colonne `validation` inexistante) : document impossible à produire en l'état | Corriger la requête (règle métier : quelles demandes sont « validées » ?) |

Ces trois générateurs sont **intégrés côté serveur** : parcours commun, sécurité, refus, anti-cache, téléchargement. Ils sont prêts pour la visionneuse dès qu'un point d'accès est décidé : ajouter `data-visionneuse-pdf` sur le lien suffit.

## 8. Règles de sécurité vérifiées

| Règle | Vérification |
|---|---|
| Autorisation serveur avant chaque consultation | La visionneuse appelle **la route existante** : `auth` et `can:voir-etats` s'appliquent. Aucun middleware retiré ni contourné |
| Rôles sans droit | Demandeur, Admin, ValidateurCommande, Supérieur : **403 sur les 10 générateurs**, aucun octet PDF renvoyé (test) |
| Droits inchangés | Le Consultant consulte toujours les états (règle A2) ; le Gestionnaire aussi |
| Identifiants dans l'URL | Les états n'ont **aucun identifiant de document** : uniquement des critères, validés côté serveur (`exists`, `integer`). Valeurs falsifiées (`1 OR 1=1`, `-1`, identifiants inexistants) : 422, aucun document |
| Documents privés et URL publiques | Aucun PDF stocké sur disque ni dans `public/` : chaque document est généré à la demande, derrière l'authentification. Seule la bibliothèque PDF.js est publique. Les 10 routes PDF ont `auth` et `can:voir-etats` (test qui parcourt toutes les routes) |
| Session expirée | Visionneuse : 401 en JSON, message « Votre session a expiré… », aucun document. Sans visionneuse : redirection vers la connexion |
| Cache | Tous les PDF et refus : `Cache-Control: no-store, no-cache, must-revalidate, private, max-age=0`, `Pragma: no-cache`, `Expires: 0`, `X-Content-Type-Options: nosniff`. La requête de la visionneuse utilise `cache: 'no-store'` |
| Erreur technique | Détails journalisés (`report()`), jamais renvoyés : le test vérifie qu'un message interne n'apparaît pas dans la réponse |
| PDF.js | `isEvalSupported: false` ; version corrigée de CVE-2024-4367 ; aucun document envoyé à un tiers (tout reste sur la même origine) |
| Messages | Insérés en texte (`textContent`), jamais en HTML : aucune injection possible depuis une réponse |

## 9. Tests fonctionnels et résultats

### 9.1 Tests automatisés (PHPUnit)

**`VisionneusePdfTest` (13 tests, nouveaux) :**
- les 9 générateurs productibles servent un PDF à la visionneuse, en affichage intégré et sans cache ;
- le téléchargement direct arrive en pièce jointe ;
- **aucune donnée** sur les 7 états, **critères invalides** et **erreur technique** (détail non exposé, journalisé) sont rendus en JSON à la visionneuse ;
- N-06 est rendue comme une erreur technique ;
- **session expirée** (401 sur les 10 générateurs) ;
- **4 rôles refusés** sur les 10 générateurs, droits du Consultant inchangés ;
- **aucune route PDF publique** ;
- **critères falsifiés** refusés ;
- composant présent une seule fois et branché sur les 7 états, avec toutes ses commandes ;
- PDF.js présent en un seul exemplaire.

**Tests existants**, tous verts sans modification :
- `EtatsSansDonneesTest` (11), `StockInitialPertinentTest` (7), `A2A3EtatsMouvementsTest` (6) ;
- tests des remplaçants temporaires, des circuits de validation, des commandes ;
- exports Excel ;
- etc.

**Suite complète :**

| Exécution | MariaDB 10.11.14 | MySQL 8.0.46 |
|---|---|---|
| Ordre normal | **729 tests : 727 réussis**, 2 échecs historiques | **729 tests : 727 réussis**, 2 échecs historiques |
| Ordre aléatoire (graine 20261129) | 729 : 727 réussis, 2 échecs historiques | 729 : 727 réussis, 2 échecs historiques |
| Assertions | 4 059 | 4 059 |

**Échecs historiques**, identiques depuis le début du projet :
- `AuthenticationTest::test_users_can_logout` ;
- `ExampleTest::test_the_application_returns_a_successful_response`.

Avant la mission : 716 tests, dont 714 réussis. **+13 nouveaux tests. Aucun test existant modifié. Aucun nouveau test en échec.**

La première exécution sous MySQL 8 a échoué sur « Connection refused » : l'instance locale s'était arrêtée au redémarrage du conteneur. Après redémarrage de MySQL 8, les deux exécutions ci-dessus ont été refaites.

### 9.2 Tests dans un navigateur réel (Chromium, local)

Jeu de données : 1 505 articles, ce qui donne un état des stocks de **66 pages**.

| Fonction | Résultat |
|---|---|
| Ouverture (bouton PDF) | ✅ Visionneuse ouverte, titre de l'état, « 1 / 66 », même onglet (1 seul), adresse inchangée, fenêtre des critères masquée. Fenêtre à 90 % × 93 % de l'écran (1366 × 768). Temps total 15,6 s, dont environ 15 s de génération DomPDF côté serveur, durée existante |
| Indicateur de chargement | ✅ Visible pendant la préparation |
| Navigation | ✅ Suivante → 2 ; saisie « 10 » → 10 ; Fin → 66 ; Début → 1 ; → → 2 ; précédente → 1 ; « précédente » désactivée en page 1 |
| Zoom | ✅ Avant : 1203 → 1506 px (253 %) ; arrière ×2 : 964 px (162 %) |
| Ajustement | ✅ À la page : 353 × 499 px dans une zone de 524 px de haut ; à la largeur : 1203 px pour 1227 px |
| Téléchargement | ✅ `etat_stock_AAAAMMJJ_HHMMSS.pdf`, 265 427 octets, en-tête `%PDF-`, **aucune nouvelle requête serveur** |
| Impression | ✅ 66 pages rendues dans le cadre d'impression, toutes chargées, en 2,1 s |
| Plein écran | ✅ Activé (élément plein écran : la fenêtre), puis quitté |
| Fermeture | ✅ Visionneuse fermée, fenêtre des critères rouverte, **dates conservées** (01/11 et 28/11/2026), adresse `/etats` |
| Échap | ✅ Ferme la visionneuse |
| Demandes par agence (fonction JavaScript existante, Select2) | ✅ Ouverture, puis retour à sa fenêtre |
| PDF hors menu « par service » (API) | ✅ Ouverture |
| Cas B : aucune donnée | ✅ **Visionneuse non ouverte** ; message d'avertissement dans la fenêtre des critères |
| Cas C : critères invalides | ✅ Visionneuse non ouverte ; message et liste des erreurs ; **critères conservés** |
| Cas D : erreur technique (N-06) | ✅ Visionneuse non ouverte ; message sans détail technique ; aucune page blanche |
| Document illisible (PDF corrompu simulé) | ✅ Message dans la visionneuse, fermeture possible |
| Session expirée (cookies effacés) | ✅ Visionneuse non ouverte ; « Votre session a expiré. Veuillez vous reconnecter, puis réessayer. » |
| Accès non autorisé (Demandeur) | ✅ Visionneuse non ouverte ; « Vous n'êtes pas autorisé à consulter ce document. » |
| Mobile (émulation iPhone 13, 390 × 664, tactile) | ✅ Fenêtre plein écran (100 % × 100 %), page ajustée à la largeur (365 px), aucun débordement horizontal, zoom au toucher |
| Tablette (émulation iPad 7ᵉ génération, 810 × 1080) | ✅ Fenêtre 90 % × 95 %, page à 702 px |
| Erreurs JavaScript | ✅ **Aucune nouvelle.** Les erreurs relevées (`$ is not defined` sur `/etats`, `Chart is not defined` sur le tableau de bord) sont **identiques sur le code publié `4246415`**, sans la visionneuse : elles existaient avant |

### 9.3 Non-régression

**Contenu des documents.** Les 9 PDF productibles ont été générés avec le code publié (`4246415`) puis avec le nouveau code, sur les mêmes données. Leur texte extrait (`pdftotext`), hors ligne « Généré le », est **identique** et le nombre de pages aussi :

| PDF | Pages |
|---|---|
| Stock en quantité | 6 |
| Stock valorisé | 5 |
| Entrées, sorties, demandes par agence, par département, par service | 1 chacun |
| Stock final | 4 |
| Stock par article | 5 |

**Autres règles :**
- calculs des états, stock initial pertinent et lignes à zéro : inchangés, couverts par leurs tests ;
- circuits des demandes et des commandes, remplacements temporaires, exports Excel : suites existantes vertes.

**Écrans.** Captures pleine page, au pixel près, code publié contre nouveau code :
- tableau de bord (Admin et Gestionnaire) ;
- utilisateurs, remplaçants temporaires, écran États, mes demandes ;
- quatre fenêtres d'états.

Les **10 écrans sont identiques** : la visionneuse n'apparaît qu'à l'ouverture d'un document.

## 10. Navigateurs et versions

| Navigateur | Statut | Détail |
|---|---|---|
| **Chromium 153.0.8010.12** (Playwright, mode sans interface) | **Testé** | Toutes les fonctions du § 9.2 |
| Chromium, émulation iPhone 13 et iPad | **Testé en émulation** | Dimensions, tactile, agent utilisateur : ce n'est **pas** Safari iOS |
| Google Chrome, Microsoft Edge, Opera, Brave | **Non testés** | Même moteur (Blink) que Chromium, ce qui rend un comportement identique très probable ; **aucun test réel**, compatibilité non déclarée |
| Mozilla Firefox | **Non testé** | Navigateur non disponible dans l'environnement (l'ajout de navigateurs à Playwright y est proscrit). Fonctions utilisées, toutes prises en charge par Firefox d'après sa documentation : modules `import()`, Fullscreen API, `Blob` et `a.download`, `iframe.print()` |
| Safari macOS | **Non testé** | Non disponible. Plein écran : variante `webkit` prévue |
| Safari iOS (iPhone, iPad) | **Non testé** | Non disponible. Limites connues de la plateforme, prévues : pas de plein écran d'élément sur iPhone (repli sur la fenêtre plein écran) ; `print()` depuis un cadre et le téléchargement par `a.download` (iOS 13+) sont à vérifier sur appareil réel |

Ces navigateurs doivent être validés manuellement sur poste réel avant la mise en production. Liste de contrôle : ouverture, 66 pages, navigation, zoom, ajustements, impression, téléchargement, plein écran, fermeture, cas B, C et D, téléphone.

## 11. Limitations restantes

1. **Navigateurs autres que Chromium non testés** (§ 10).
2. **Temps de génération** des gros états (15 s pour 66 pages) : il est dû aux calculs existants, une requête par article. La visionneuse affiche la progression ; les calculs ne sont pas modifiés.
3. **Impression :** les pages sont imprimées en images à 150 ppp. La qualité est adaptée aux rapports, mais le texte n'est pas sélectionnable dans l'aperçu d'impression. Il n'y a pas de bouton « Imprimer » dans les fenêtres des états, qui n'en avaient pas : l'impression se fait depuis la visionneuse.
4. **PDF hors menu** (8, 9, 10) sans point d'accès dans l'interface : arbitrage du § 7.
5. **Anomalie N-06** non corrigée (règle métier à préciser).
6. **Erreurs JavaScript existantes** (`$ is not defined`, `Chart is not defined`) : antérieures à la mission, hors périmètre.

## 12. Captures avant / après

Captures prises en local et conservées hors du dépôt :

| Capture | Contenu |
|---|---|
| `01_visionneuse_ouverte.png` | État des stocks de 66 pages dans la visionneuse |
| `02_zoom_200.png` | Zoom 200 % |
| `03_plein_ecran.png` | Plein écran |
| `04_cas_B_aucune_donnee.png` | Message d'absence de données dans la fenêtre des critères |
| `05_cas_C_criteres.png` | Critères invalides et liste des erreurs |
| `06_demandes_par_agence.png` | Demandes par agence |
| `07_cas_D_erreur_technique.png` | Erreur technique (N-06) |
| `08_document_illisible.png` | Document illisible |
| `09_non_autorise.png` | Accès refusé |
| `10_mobile.png`, `10_tablette.png` | Affichage téléphone et tablette |

**Avant :** le document s'ouvrait dans un **nouvel onglet**. Dans Chromium sans lecteur PDF, cet onglet restait **blanc** (constat de la mission précédente). Il n'y a pas de capture exploitable d'un onglet vide.

## 13. Utilisation du composant (développeurs)

Le composant est disponible sur **toutes les pages** qui utilisent le gabarit `includes.master`.

### 13.1 Côté serveur : servir un PDF

Dans l'action qui génère le document, garder les contrôles d'accès habituels (middleware `auth`, `can:…`, politique) et renvoyer :

```php
use App\Pdf\ReponsePdf;
use Barryvdh\DomPDF\Facade\Pdf;

$pdf = Pdf::loadView('mon_module.mon_document', $donnees);

return ReponsePdf::document($pdf, 'mon_document.pdf', $request);
```

Effets :
- affichage intégré, ou pièce jointe si `?telecharger=1` ;
- aucune mise en cache.

Pour un **refus** destiné à la visionneuse :

```php
if (ReponsePdf::demandeParVisionneuse($request)) {
    return ReponsePdf::refus('aucune_donnee', 'Aucune donnée disponible…');           // 422
    // ou ReponsePdf::refus('criteres_invalides', $message, $validateur->errors()->toArray());
    // ou ReponsePdf::refus('erreur_technique', $message, [], 500);                    // après report($e)
}
```

Pour les états, le trait `App\Http\Controllers\Etats\GenereEtats` fait tout cela : méthodes `criteresEtat`, `produireEtat` et `pdfEtat`.

### 13.2 Côté écran : ouvrir un PDF

**Déclaratif, sans JavaScript à écrire.**

Sur un formulaire `GET` :

```html
<form method="GET" action="{{ route('mon_module.pdf') }}" data-visionneuse-pdf data-visionneuse-titre="Mon document">
    …
    <button type="submit" class="btn btn-danger">PDF</button>
</form>
```

Sur un lien :

```html
<a href="{{ route('mon_module.pdf', $id) }}" data-visionneuse-pdf data-visionneuse-titre="Mon document">Consulter</a>
```

Ajouter `data-visionneuse-imprimer` pour ouvrir puis imprimer.

**Programmatique :**

```js
GestokPdf.ouvrir(url, { titre: 'Mon document', declencheur: element }); // promesse : true si affiché
GestokPdf.imprimer(url, { titre: 'Mon document' });                      // ouvre puis imprime
GestokPdf.telecharger(url);                                              // téléchargement direct
```

Règles :
- `declencheur` sert à placer les messages de refus : dans la fenêtre Bootstrap qui contient l'élément, sinon en haut de la page. Il sert aussi à désactiver le bouton pendant le chargement et à rouvrir la fenêtre d'origine à la fermeture.
- Les refus (aucune donnée, critères, erreur technique, session, droits) sont affichés automatiquement : rien à coder dans le module.
- Ne jamais rendre une route PDF publique, ni retirer un middleware pour la visionneuse : elle utilise la session de l'utilisateur.
- Un seul exemplaire de PDF.js (`public/assets/pdfjs`) : procédure de mise à jour dans `LISEZMOI-GESTOK.md`.

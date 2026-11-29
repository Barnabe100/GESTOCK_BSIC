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
| 10 | Demandes validées | `EtatDemandeController@demandesValideesPdf` | `etats.demandes.validees.pdf` | `etats/demandes/demandes_validees` | **Aucun** (entrée en commentaire) | Lien en commentaire ; erreur 500 au moment de l'audit (N-06), **corrigée depuis** (§ 15) |

**Fichiers de vues inutilisés**, non inclus par aucune page et non modifiés :
- `etats/partials/demandes.blade.php`, `etats/partials/articles.blade.php` ;
- `etats/scripts/demandes.blade.php` ;
- `etats/articles/menu.blade.php`, `etats/commandes/menu.blade.php` ;
- `etats/index.blade copy.php`, `etats/modals/sorties-stock.blade copy.php`.

**Cause de N-06** *(constat historique au 29/11/2026, avant le § 15)*. La requête filtrait sur `demandes.validation`, colonne qui n'existe pas (`SQLSTATE 42S22`). La corriger était une modification métier, non faite dans ce lot.

**État actuel :** corrigée après arbitrage (§ 15). Le filtre est désormais `validation_finale = 1`.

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
| 10 : demandes validées | Parcours commun. Lors de l'intégration, l'anomalie N-06 était rendue comme une erreur technique propre, au lieu d'une page d'erreur 500. **Depuis le § 15 :** document des demandes définitivement validées, ou message d'absence de données |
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
| 10. Demandes validées | Entrée en commentaire. Anomalie N-06 (colonne `validation` inexistante) **corrigée au § 15** : le document est de nouveau productible | Arbitrage rendu (`validation_finale = 1`). L'entrée de menu reste désactivée |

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
- « Demandes validées » : à l'origine, rendue comme une erreur technique (N-06). Depuis le § 15, ce test est remplacé par `test_demandes_validees_n06_corrigee_dans_la_visionneuse` : absence de données, puis PDF ;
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
| Cas D : erreur technique | ✅ Visionneuse non ouverte ; message sans détail technique ; aucune page blanche. Essai réalisé à l'époque avec N-06, aujourd'hui corrigée. Depuis, le cas D se vérifie avec le scénario contrôlé R13 (§ 14.3, refait au § 16) |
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
5. ~~Anomalie N-06 non corrigée~~ : **corrigée** (§ 15).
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
| `07_cas_D_erreur_technique.png` | Erreur technique (capture prise avec N-06, avant sa correction) |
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
GestokPdf.ouvrir(url, { titre: 'Mon document', declencheur: element, bouton: boutonPdf }); // promesse : true si affiché
GestokPdf.imprimer(url, { titre: 'Mon document' });                      // ouvre puis imprime
GestokPdf.telecharger(url);                                              // téléchargement direct
```

Règles :
- `declencheur` sert à placer les messages de refus : dans la fenêtre Bootstrap qui contient l'élément, sinon en haut de la page. Il sert aussi à désactiver le bouton pendant le chargement et à rouvrir la fenêtre d'origine à la fermeture.
- `bouton` (facultatif) désigne le bouton à désactiver pendant le chargement. Il est utile quand le bouton n'est pas dans le formulaire déclencheur, comme dans les fenêtres des demandes par agence et par département. Sans lui, c'est le bouton d'envoi du formulaire, ou le lien lui-même.
- **Un seul chargement à la fois :** toute demande d'ouverture faite pendant un chargement est ignorée (double clic, second déclencheur). Le verrou est levé à la fin de la requête, qu'elle réussisse, soit refusée ou échoue.
- Les refus (aucune donnée, critères, erreur technique, session, droits) sont affichés automatiquement : rien à coder dans le module.
- Ne jamais rendre une route PDF publique, ni retirer un middleware pour la visionneuse : elle utilise la session de l'utilisateur.
- Un seul exemplaire de PDF.js (`public/assets/pdfjs`) : procédure de mise à jour dans `LISEZMOI-GESTOK.md`.

---

## 14. Arbitrages fonctionnels du 29/11/2026

**Aucune modification de code.** Seul ce rapport est complété. Le commit `d8f83ec` n'est pas modifié ; aucune requête n'est corrigée.

### 14.1 Décisions appliquées : PDF sans entrée de menu

| Document | Décision | Situation dans le code |
|---|---|---|
| Demandes par service | Conservé **sans entrée de menu** | Entrée en commentaire dans `etats/demandes/menu.blade.php`, inchangée |
| Stock par article | Conservé **sans entrée de menu** | Inclusion `etats.articles.menu` en commentaire dans `etats/index.blade.php`, inchangée |

**Compatibilité technique avec la visionneuse conservée** (commit `d8f83ec`) :
- les deux générateurs passent par le parcours serveur commun ;
- ils s'ouvrent dans la visionneuse par `GestokPdf.ouvrir(url)`, ouverture vérifiée dans Chromium pour « par service » ;
- ils sont couverts par `VisionneusePdfTest` (PDF servi, aucun cache, refus 401 et 403).

**Menus et droits** (`auth`, `can:voir-etats`) : non modifiés.

**Constat lié à N-06 (§ 14.2)** *(constat historique au 29/11/2026, avant le § 15)*. Le PDF « par service » affichait une colonne « Validation » calculée sur la même colonne inexistante (`$demande->validation`), donc toujours « Non validée ».

**État actuel :** corrigé au § 15, pour le PDF et pour l'Excel « par service » (§ 15.4).

### 14.2 Analyse du rapport « Demandes validées » (N-06)

> **Statut :** analyse rédigée **avant** l'arbitrage. Elle décrit le code de l'époque (filtre sur l'ancienne colonne `validation`). La décision (`validation_finale = 1`, interprétation 1) et les corrections figurent au § 15 ; les constats ci-dessous au présent sont donc historiques.

#### a) Modèle et colonnes réellement disponibles

La table `demandes` est créée par la migration `2026_04_14_173510_create_demandes_table.php`, identique sur `main` et sur la branche. Aucune autre migration ne la modifie.

| Groupe | Colonnes |
|---|---|
| Identité | `id`, `date`, `objet`, `description`, `archiver`, `statut` (texte libre, nullable), `user_id` |
| Niveau 1 : supérieur | `validation_superieur` (booléen), `date_validation_superieur`, `commentaire_superieur`, `superieur_id` |
| Niveau 2 : gestionnaire | `validation_gestionnaire`, `date_validation_gestionnaire`, `commentaire_gestionnaire`, `gestionnaire_id` |
| Niveau 3 : validation finale | `validation_finale`, `date_validation_finale`, `commentaire_validation_finale`, `validateur_final_id` |
| Livraison et réception | `livraison`, `date_livraison`, `confirmation_reception`, `commentaire_reception`, `reception_par`, `date_reception` |

**Il n'existe aucune colonne `validation`.** La requête du rapport (`where('validation', 1)`) échoue donc (`SQLSTATE 42S22`).

**Origine, d'après l'historique Git :**
- La première version de la migration (`e8d3fd8`, 14/04/2026) avait une colonne unique `validation`.
- Elle a ensuite été **modifiée sur place**, sans nouvelle migration : `validation_gestionnaire` dans `2288ad1` (31/05/2026), puis les trois niveaux dans `4fc7429` (18/06/2026).
- Le rapport, son export Excel et deux autres usages ont gardé l'ancienne colonne.

**Conséquence importante pour la production.** Une migration modifiée après son exécution ne change pas une base déjà migrée. Selon la date de constitution de la base de production, la table `demandes` peut donc :
- encore contenir l'ancienne colonne `validation`, figée et non alimentée par le code actuel ;
- ou ne pas la contenir, comme en local.

**Ce point doit être vérifié en lecture seule** par l'administrateur de la base, par exemple avec une requête sur `information_schema.columns` pour la table `demandes`. Le script de diagnostic des comptes ne permet pas de le constater : ses droits par colonne masquent les colonnes non accordées.

#### b) Statuts et transitions du circuit (code actuel, `DemandeController`)

| Étape | Action et droit | Condition vérifiée | Écritures | Statut obtenu |
|---|---|---|---|---|
| Création | `store` (demandeur) | — | — | « En préparation » |
| Soumission | `soumettre` (propriétaire) | Statut « En préparation », au moins un article | — | « En attente supérieur » |
| Niveau 1 : validation | `validerSuperieur` (politique `deciderSuperieur` : rôle Supérieur, même entité, jamais sa propre demande ; second titulaire ou intérim possibles) | Statut « En attente supérieur », `validation_superieur` = 0 | `validation_superieur` = 1, `superieur_id`, date | « En attente gestionnaire » |
| Niveau 1 : rejet | `rejeterSuperieur` | Statut « En attente supérieur » | `validation_superieur` = 0, commentaire | « En préparation » |
| Niveau 2 : quantités accordées | `valider` (`deciderGestionnaire`, capacité `traiter-demandes`) | `validation_superieur` = 1, pas de validation finale ni de livraison | Quantités accordées ; à la première saisie, `validation_gestionnaire` = 1, `gestionnaire_id`, date | « En attente validation finale » (resaisie possible tant que la validation finale n'est pas faite) |
| Niveau 2 : rejet | `rejeterGestionnaire` | Statut « En attente gestionnaire » | Les trois indicateurs remis à 0 | « En préparation » |
| Niveau 3 : validation finale | `validationFinale` (`deciderFinale`, capacité `valider-finale-demandes`) | `validation_gestionnaire` = 1, statut « En attente validation finale », ni validation finale ni livraison | `validation_finale` = 1, `validateur_final_id`, date | « En attente livraison » |
| Niveau 3 : rejet | `rejeterFinale` | Statut « En attente validation finale », ni validation finale ni livraison | Les trois indicateurs remis à 0 | « En préparation » |
| Livraison | `livrer` (capacité `traiter-demandes`) | `validation_gestionnaire` = 1 **et** `validation_finale` = 1, pas encore livrée | `livraison` = 1, date, stock déduit | « En attente réception demandeur » |
| Réception | `confirmerReception` (demandeur ou personne autorisée) | Autorisation `peutConfirmerReception` | `confirmation_reception` = 1, `reception_par`, date | « Livrée - Demande clôturée » |

**Statuts lus dans le code mais jamais écrits par le circuit actuel :**

| Statut | Où il apparaît | Constat |
|---|---|---|
| « En attente accord demandeur » | `validerDemandeur`, listes | Aucune action ne le pose (point Q8, hors périmètre) |
| « Rejetée », « Rejetée gestionnaire », « Rejetée validation finale » | Filtres de listes, badges | Les rejets ramènent désormais à « En préparation » ; ces statuts ne peuvent exister que dans des données anciennes |
| « Validée » | — | **Jamais écrit pour une demande.** Il n'existe que dans des libellés d'export |

#### c) Niveaux de validation : successifs, non alternatifs

- **Trois niveaux successifs et obligatoires**, dans cet ordre : supérieur, puis gestionnaire, puis validation finale. Chaque niveau exige le précédent : le gestionnaire exige `validation_superieur`, la validation finale exige `validation_gestionnaire`, la livraison exige les deux derniers.
- **Les alternatives existent seulement entre personnes d'un même niveau :** deux titulaires supérieurs, ou un intérim, pour le niveau 1. Elles n'existent pas entre niveaux : aucun chemin ne saute un niveau.
- **Tout rejet** (supérieur, gestionnaire ou final) ramène la demande à « En préparation » et remet les indicateurs à 0 : elle doit repasser par les trois niveaux.
- **La validation finale est irréversible.** Une fois `validation_finale` = 1, plus aucun rejet n'est possible : le rejet final exige `validation_finale` = 0, et les rejets antérieurs ne s'appliquent qu'aux statuts qui précèdent. La demande ne peut plus que être livrée, puis clôturée.

#### d) Définition métier déductible du code

> **Une demande est définitivement validée lorsque `validation_finale` = 1.**
> - C'est le dernier niveau de validation : il exige les deux précédents, et aucun rejet n'est plus possible ensuite.
> - Dans le circuit actuel, cela correspond exactement aux statuts « En attente livraison », « En attente réception demandeur » et « Livrée - Demande clôturée ».

L'indicateur est plus fiable que le texte du statut : `statut` est un texte libre, et des statuts anciens peuvent subsister. Les deux concordent pour toute demande traitée par le circuit actuel.

#### e) Interprétations possibles de « Demandes validées »

| N° | Interprétation | Condition exacte (colonnes existantes) | Statuts correspondants (circuit actuel) | Conséquences sur le rapport |
|---|---|---|---|---|
| **1** | **Validées définitivement** (validation finale faite) | `validation_finale = 1` et `archiver = 0` | En attente livraison, En attente réception demandeur, Livrée - Demande clôturée | Liste stable : une demande n'en sort jamais. Elle inclut les demandes livrées et clôturées, que les états « par agence » et « par département » couvrent déjà, mais sans le détail des articles. Date de référence possible : `date_validation_finale` |
| 2 | Validées par le supérieur (premier niveau franchi) | `validation_superieur = 1` et `archiver = 0` | En attente gestionnaire, En attente validation finale, puis les trois statuts de l'interprétation 1 | Inclut des demandes encore susceptibles d'être rejetées. Une demande peut **sortir** du rapport après un rejet, car l'indicateur est remis à 0 : rapport instable |
| 3 | Quantités accordées par le gestionnaire | `validation_gestionnaire = 1` et `archiver = 0` | En attente validation finale, puis les trois statuts de l'interprétation 1 | Inclut les demandes en attente de validation finale, encore rejetables : même instabilité |
| 4 | Validées, non encore livrées (à livrer) | `validation_finale = 1` et `livraison = 0` et `archiver = 0` | En attente livraison | Rapport opérationnel (travail à faire par le gestionnaire). Exclut l'historique livré |
| 5 | Livrées et clôturées | `statut = 'Livrée - Demande clôturée'` (ou `confirmation_reception = 1`) et `archiver = 0` | Livrée - Demande clôturée | Ce n'est plus une notion de validation ; double emploi avec les états par agence et par département |
| — | Statut « Validée » | `statut = 'Validée'` | Aucun | **À écarter** : ce statut n'est jamais écrit, le rapport serait toujours vide |
| — | Ancienne colonne `validation` | — | — | **À écarter** : absente du schéma actuel ; en production, éventuellement présente mais non alimentée (§ a) |

#### f) Recommandation

**Fonctionnelle : retenir l'interprétation 1**, les demandes définitivement validées. C'est la seule fidèle au mot « validées » dans un circuit à trois niveaux : la décision ne peut plus être remise en cause, et la liste est stable. L'interprétation 4 peut faire l'objet d'un rapport distinct si un suivi « à livrer » est souhaité.

**Technique, sous réserve de votre autorisation :**
1. Remplacer `where('validation', 1)` par `where('validation_finale', 1)`, en gardant `where('archiver', 0)`, dans `EtatDemandeController::demandesValideesPdf` **et** `DemandesValideesExport` (même anomalie côté Excel). Aucune migration, aucune nouvelle colonne.
2. Colonne « Validation » du document : la remplacer par la date de validation finale et le statut réel, plutôt qu'un libellé fixe « Validée ».
3. Même cause, à arbitrer en même temps :
   - colonne « Validation » du PDF « par service » et de `DemandesParServiceExport` (toujours « Non validée ») ;
   - colonne « Validation » de l'export général des demandes, `DemandesExport` (Excel et CSV de la liste des demandes), toujours « En attente ».

   La même règle (`validation_finale`) les rendrait cohérents.
4. Le rapport reste **hors menu**, conformément à votre décision. Il serait ainsi utilisable par lien ou par l'API de la visionneuse, si un point d'accès est décidé plus tard.
5. **Avant tout déploiement :** vérifier en lecture seule si la base de production contient encore une colonne `validation` sur `demandes` (§ a). Si oui, elle ne doit pas être réutilisée, car elle n'est plus alimentée.

Aucune correction ne sera faite sans votre arbitrage : choix de l'interprétation, puis périmètre (rapport seul, ou aussi les colonnes « Validation » des exports).

### 14.3 Procédure de recette manuelle multinavigateur

**Statut actuel des navigateurs.** Seul Chromium 153 a été testé, en local (§ 9 et 10). **Chrome, Edge, Firefox, Safari macOS et Safari iOS ne sont pas validés** : cette procédure sert à les valider.

#### Prérequis

1. **Environnement :** recette ou préproduction, avec la branche à valider. **Jamais la production.**
2. **Comptes de test :**
   - Gestionnaire, Consultant, SuperAdmin (droit aux états) ;
   - Demandeur (sans droit aux états).
3. **Données de recette :**
   - une période **avec données** pour les 7 états ;
   - une période **sans données** (par exemple janvier 2020) ;
   - un état **volumineux**, de plus de 50 pages (état des stocks en quantité, avec plusieurs centaines d'articles).
4. **Appareils :**
   - poste Windows avec Chrome et Edge à jour ;
   - poste avec Firefox à jour ;
   - Mac avec Safari à jour ;
   - iPhone (et si possible iPad) avec Safari à jour ;
   - une imprimante, ou l'impression en PDF du système.
5. **Grille de résultats :** pour chaque navigateur, noter la version exacte (menu « À propos ») et le système. Pour chaque test : **OK**, **KO** (avec capture et description) ou **Non applicable**.

#### Scénarios (à dérouler dans chaque navigateur)

| N° | Domaine | Étapes | Résultat attendu |
|---|---|---|---|
| R1 | Affichage | Gestionnaire → États → « Etat des stocks en quantité » ; période avec données ; bouton **PDF** | Indicateur « Préparation du document… » ; visionneuse dans une grande fenêtre (environ 90 % de l'écran) ; titre de l'état ; page 1 lisible, nette, logo et tableaux corrects ; **aucun nouvel onglet** ; adresse de la page inchangée |
| R2 | Affichage (7 états) | Répéter R1 pour les 7 états, y compris « par agence » et « par département » avec un filtre | Chaque document s'ouvre dans la visionneuse avec le bon titre |
| R3 | Volumineux | État de plus de 50 pages | Chargement avec pourcentage ; ouverture sans blocage du navigateur ; « 1 / N » correct |
| R4 | Navigation | Boutons ‹ ›, saisie d'un numéro puis Entrée, touches ← → Début Fin | La page affichée et le compteur suivent ; ‹ désactivé en page 1, › en dernière page |
| R5 | Zoom | Boutons zoom + et −, liste des pourcentages | Le document grossit et rétrécit ; le pourcentage affiché suit ; défilement possible quand le document dépasse |
| R6 | Ajustements | « Ajuster à la largeur », puis « Ajuster à la page » ; redimensionner la fenêtre | Largeur : la page occupe la largeur. Page : la page entière est visible. Réajustement automatique après redimensionnement |
| R7 | Impression | Bouton **Imprimer** sur l'état de plus de 50 pages | Message « Préparation de l'impression : page x sur N » ; la boîte d'impression du navigateur s'ouvre ; l'aperçu contient **toutes les pages**, une par feuille, lisibles, sans l'écran de GESTOK autour |
| R8 | Téléchargement | Bouton **Télécharger** | Fichier `etat_…_AAAAMMJJ_HHMMSS.pdf` enregistré, qui s'ouvre dans un lecteur PDF avec le même contenu |
| R9 | Plein écran | Bouton plein écran, puis de nouveau (ou Échap) | La visionneuse occupe tout l'écran, puis revient à la fenêtre ; le document se réajuste |
| R10 | Fermeture | Bouton **Fermer**, puis rouvrir et fermer par la croix, puis par Échap | Retour à l'écran des états ; la fenêtre des critères se rouvre avec **les mêmes dates et filtres** ; aucun onglet supplémentaire |
| R11 | Absence de données | Période sans données ; bouton PDF | **Pas de visionneuse** ; message jaune « Aucune donnée disponible pour la période et les critères sélectionnés… » dans la fenêtre des critères ; dates conservées |
| R12 | Critères invalides | Date de fin antérieure à la date de début ; bouton PDF | Pas de visionneuse ; message rouge et détail « La date de fin doit être égale ou postérieure à la date de début. » ; critères conservés |
| R13 | Erreur technique (scénario contrôlé) | Écran États, fenêtre « Etat des entrées de stock », période avec données. Dans la console du navigateur, coller le **code R13** (ci-dessous), qui simule pour les seules routes PDF la réponse d'erreur technique du serveur. Cliquer sur **PDF**. Recharger ensuite la page (F5) pour revenir au fonctionnement normal | Pas de visionneuse, pas de page blanche ; message rouge « Une erreur technique est survenue… », sans aucun détail technique ; bouton PDF de nouveau actif ; critères conservés. **Variante coupure réseau :** message « Le document n'a pas pu être chargé… » |
| R14 | Session expirée | Ouvrir les états ; dans un autre onglet, se déconnecter ; revenir et cliquer sur PDF | Pas de visionneuse ; message « Votre session a expiré. Veuillez vous reconnecter, puis réessayer. » |
| R15 | Sécurité : accès refusé | Compte Demandeur : vérifier l'absence du menu États ; saisir directement l'adresse `…/etats/stocks/pdf?date_debut=2026-01-01&date_fin=2026-12-31` | Aucun document ; page « accès refusé » (403) |
| R16 | Sécurité : adresse copiée | Copier l'adresse d'un PDF (outils de développement, onglet Réseau) et l'ouvrir dans une fenêtre de navigation privée | Page de connexion : aucun document sans session |
| R17 | Sécurité : cache | Outils de développement, onglet Réseau : réponse d'un PDF | En-têtes `Cache-Control: no-store, no-cache, must-revalidate, private, max-age=0` et `X-Content-Type-Options: nosniff`. Après déconnexion, le bouton « Précédent » ne réaffiche aucun document |
| R18 | Excel inchangé | Bouton **Excel** d'un état avec données, puis sans données | Avec données : fichier téléchargé comme avant. Sans données : retour à l'écran avec le message |
| R19 | Mobile et tablette | Sur iPhone ou iPad : R1, R4, R5, R6, R8 à R11 ; rotation de l'appareil | Sur iPhone, visionneuse en plein écran, barre d'outils lisible et utilisable au doigt, sans débordement horizontal ; réajustement après rotation |

**Code R13** (simulation locale à l'onglet, sans effet sur le serveur, les données ni le circuit) :

```js
window.__fetchOrigine = window.fetch;
window.fetch = (url, options) => String(url).includes('/pdf')
  ? Promise.resolve(new Response(JSON.stringify({ statut: 'erreur_technique',
      message: "Une erreur technique est survenue pendant la génération de l'état. Veuillez réessayer ; si le problème persiste, contactez l'administrateur." }),
      { status: 500, headers: { 'Content-Type': 'application/json' } }))
  : window.__fetchOrigine(url, options);
// Variante coupure réseau : remplacer Promise.resolve(…) par Promise.reject(new TypeError('Failed to fetch')).
// Retour à la normale : window.fetch = window.__fetchOrigine; ou recharger la page.
```

**Ce que R13 valide, et ce qu'il ne valide pas :**
- Il valide, dans chaque navigateur, l'affichage côté écran d'une erreur technique (message, aucune visionneuse, bouton réactivé), de façon reproductible et sans toucher aux données ni au circuit.
- La **production côté serveur** de cette réponse (exception journalisée, message sans détail) est démontrée par les tests automatisés `VisionneusePdfTest::test_erreur_technique_message_sans_detail_et_journalisee` et `EtatsSansDonneesTest::test_erreur_technique_distinguee_et_journalisee`. Ils simulent une panne du moteur PDF ou Excel sur `gestok_test`.

#### Points d'attention propres à chaque navigateur

| Navigateur | À vérifier particulièrement | Comportement prévu |
|---|---|---|
| **Chrome** | R7, R9 | Même moteur que Chromium testé : comportement attendu identique |
| **Edge** | R7, R8 (téléchargement selon les réglages d'Edge) | Moteur identique à Chrome |
| **Firefox** | R1 (chargement du module PDF.js), R7 (impression depuis un cadre caché), R9 | Prise en charge des modules, de l'API Fullscreen et de `print()` sur un cadre, d'après la documentation de Firefox, **non vérifiée** |
| **Safari macOS** | R7, R8, R9 (variante `webkit` du plein écran) | Prévu dans le code, **non vérifié** |
| **Safari iOS** | R7 : `print()` depuis un cadre peut imprimer la page entière plutôt que les seules pages du document. R8 : `a.download` ouvre le partage ou l'aperçu selon la version d'iOS. R9 : pas de plein écran d'élément sur iPhone, la fenêtre passe en plein écran à la place | **Limites probables à confirmer.** Si R7 échoue, le contournement est R8 (télécharger, puis imprimer depuis l'aperçu iOS), à décider |

#### Critères d'acceptation

| Verdict | Condition |
|---|---|
| **Validé** | R1 à R18 OK (R19 pour Safari iOS) |
| **Validé avec réserve** | Seuls R7, R8 ou R9 échouent, avec un contournement documenté |
| **Non validé** | Tout échec de R1 à R6 (affichage, navigation, zoom), de R10 à R17 (fermeture, refus, sécurité) ou de R18. **Un échec de R15, R16 ou R17 bloque la mise en production** |

Les résultats (version, système, OK / KO / Non applicable par scénario, captures des KO) sont à joindre à ce rapport. **Aucun navigateur ne sera déclaré compatible sans ces résultats.**

---

## 15. Correction des cinq sorties de validation des demandes (N-06)

Cinq sorties sont concernées : quatre au § 15.1 à 15.3, la cinquième (Excel « par service ») au § 15.4.

**Décision métier appliquée :** une demande est définitivement validée lorsque `validation_finale = 1`. Le circuit (supérieur, gestionnaire, validation finale) n'est pas modifié.

### 15.1 Analyse préalable

| N° | Sortie | Code | Constat avant correction |
|---|---|---|---|
| 1 | PDF « Demandes validées » | `EtatDemandeController::demandesValideesPdf` | Filtre `where('validation', 1)` sur une colonne inexistante : erreur SQL, rendue en erreur technique |
| 2 | Excel « Demandes validées » | `App\Exports\Etats\DemandesValideesExport` | Même filtre que le PDF : même erreur. Libellé fixe « Validée » |
| 3 | PDF « Demandes par service » | Vue `etats/demandes/demandes_par_service.blade.php` | Colonne « Validation » calculée sur `$demande->validation`, toujours vide : toujours « Non validée ». Filtre de liste : demandes non archivées (inchangé) |
| 4 | Export Excel et CSV de la liste des demandes | `App\Exports\DemandesExport`, même classe pour les deux formats | Colonne « Validation » toujours « En attente », pour la même raison. Filtre : demandes non archivées (inchangé) |

**Requêtes partagées :**
- Les sorties 1 et 2 utilisaient deux copies du même filtre. Elles reposent maintenant sur **une seule définition**, dans le modèle `Demande` (§ 15.2).
- Les sorties 3 et 4 n'ont pas de filtre de validation : seule leur colonne est corrigée.
- `validation_finale` est bien la colonne posée par `DemandeController::validationFinale` et remise à 0 par les rejets.

**Hors périmètre, non modifiés et signalés :**

| Élément | Constat |
|---|---|
| `App\Exports\Etats\DemandesParServiceExport` (Excel « par service », route `etats.demandes.par_service.excel`, sans entrée de menu) | Hors périmètre au moment du § 15.1 (même anomalie que la sortie 3). **Corrigé depuis**, après arbitrage (§ 15.4) : plus de divergence avec le PDF « par service » |
| Vue `demandes/indexByUser.blade.php` | Utilise l'ancienne colonne ; vue inutilisée, référencée nulle part |
| Ligne en commentaire dans `DemandeController` | Sans effet |
| Cast `'validation' => 'boolean'` du modèle `Demande` | Inutilisé, laissé en l'état |

### 15.2 Corrections appliquées

| Fichier | Modification |
|---|---|
| `app/Models/Demande.php` | **Définition unique :** portée `definitivementValidees()` (`where('validation_finale', 1)`) et méthode `estDefinitivementValidee()` (`(bool) validation_finale`) |
| `app/Http/Controllers/Etats/EtatDemandeController.php` | Sortie 1 : `where('validation', 1)` remplacé par `definitivementValidees()` ; `where('archiver', 0)` conservé |
| `app/Exports/Etats/DemandesValideesExport.php` | Sortie 2 : même remplacement, mêmes critères que le PDF |
| `resources/views/etats/demandes/demandes_par_service.blade.php` | Sortie 3 : `$demande->validation` remplacé par `$demande->estDefinitivementValidee()` ; libellés « Validée » et « Non validée » et mise en page inchangés |
| `app/Exports/DemandesExport.php` | Sortie 4 : même remplacement ; libellés « Validée » et « En attente », colonnes et ordre inchangés |
| `app/Exports/Etats/DemandesParServiceExport.php` | Sortie 5 (§ 15.4) : `$demande->validation` remplacé par `$demande->estDefinitivementValidee()` ; libellés, colonnes et style inchangés |
| `tests/Feature/Etats/DemandesValideesTest.php` | **Nouveau** : 8 tests au § 15.3, 9 au § 15.4 |
| `tests/Feature/Visionneuse/VisionneusePdfTest.php` | Le test qui verrouillait l'anomalie N-06 (erreur 500 attendue) est **remplacé** par le comportement corrigé : message d'absence de données, puis PDF |

**Non modifiés :**
- menus, y compris les entrées « par service » et « stock par article », toujours en commentaire ;
- rôles, permissions, middlewares et droits ;
- statuts, transitions, rejets, reprise et livraison ;
- structure de la base (aucune migration) ;
- autres rapports et exports ;
- mise en page des vues.

### 15.3 Tests

**`DemandesValideesTest` (8 tests).** Jeu de données : une demande par étape du circuit. Le rejet final et la validation finale passent par les **vraies actions** du circuit (`demandes.rejet.finale`, `demandes.validation.finale`).

| Situation | `validation_finale` | Attendu | 4 sorties |
|---|---|---|---|
| En préparation (brouillon) | 0 | Non validée | ✅ |
| En attente gestionnaire (supérieur validé) | 0 | Non validée | ✅ |
| En attente validation finale (gestionnaire validé) | 0 | Non validée | ✅ |
| **Rejetée** par le valideur final, puis **remise en préparation** (vraie action) | 0, indicateurs remis à zéro | Non validée | ✅ |
| **En attente de livraison**, après validation finale (vraie action) | 1 | Validée | ✅ |
| **En attente de réception** | 1 | Validée | ✅ |
| **Livrée et clôturée** | 1 | Validée | ✅ |
| Ancien statut texte « Validée », sans validation finale | 0 | Non validée (le statut texte n'est pas la référence) | ✅ |
| Archivée avec validation finale | 1 | Exclue des quatre sorties (filtre existant `archiver = 0`) | ✅ |

**Contrôles complémentaires (verts) :**
- colonnes et en-têtes des exports inchangés :
  - Excel « validées » : Objet, Date, Utilisateur, Validation ;
  - liste : Objet, Date, Utilisateur, Validation, Description ;
- Excel « validées » téléchargé en `.xlsx` ; export de la liste en Excel et en CSV ;
- sans demande définitivement validée : message d'absence de données dans la visionneuse ;
- droits inchangés : le Demandeur est refusé (403) sur les PDF et l'Excel des états, et sur l'export CSV de la liste.

**Témoin.** Les 8 tests ont été rejoués sur l'ancien code (corrections retirées temporairement) : **8 sur 8 échouent** (3 erreurs, 5 échecs). Ils détectent donc bien l'anomalie.

**Preuve de cohérence.** Le test `test_coherence_des_quatre_sorties` compare les listes des demandes définitivement validées (« Livree cloturee », « Attente reception », « A valider ») de quatre sources :
- PDF « validées » : données réellement transmises à la vue par la route ;
- Excel « validées » ;
- PDF « par service » : demandes marquées « Validée » ;
- export de la liste : lignes « Validée ».

Les quatre listes sont **identiques**.

**Suite complète :**

| Exécution | MariaDB 10.11.14 | MySQL 8.0.46 |
|---|---|---|
| Ordre normal | **737 tests : 735 réussis**, 2 échecs historiques | **737 tests : 735 réussis**, 2 échecs historiques |
| Ordre aléatoire (graine 20261129) | 737 : 735 réussis, 2 échecs historiques | 737 : 735 réussis, 2 échecs historiques |

**Échecs historiques**, inchangés :
- `AuthenticationTest::test_users_can_logout` ;
- `ExampleTest::test_the_application_returns_a_successful_response`.

Avant cette correction : 729 tests (727 réussis). **+8 nouveaux tests ; un test existant remplacé**, celui qui attendait l'erreur N-06.

**Non-régression :**
- états avec période (7), stock initial pertinent, lignes à zéro ;
- visionneuse (refus, sécurité, anti-cache) ;
- 22 routes d'états ;
- circuits de validation, remplacements temporaires, exports Excel.

Tous restent verts sans modification, à l'exception du test N-06 remplacé.

### 15.4 Harmonisation de l'export Excel « Demandes par service »

**Décision :** corriger aussi `DemandesParServiceExport`, selon la même référence `validation_finale = 1`.

| Élément | Détail |
|---|---|
| Expression d'origine | `'validation' => $demande->validation ? 'Validée' : 'Non validée'` : ancienne colonne, donc toujours « Non validée » |
| Correction | `$demande->validation` remplacé par la méthode centralisée `$demande->estDefinitivementValidee()`, la même que le PDF « par service » |
| Inchangé | Requête (demandes non archivées), colonnes (Objet, Date, Utilisateur, Service, Validation), en-têtes, libellés « Validée » et « Non validée », style, route `etats.demandes.par_service.excel` (sans entrée de menu), droits `voir-etats` |

**Tests :** `test_5_excel_demandes_par_service_coherent_avec_le_pdf` (nouveau), et `test_coherence_des_quatre_sorties` étendu à cette cinquième source.

| Situation | Attendu | Résultat |
|---|---|---|
| `validation_finale = 0` (brouillon, attente gestionnaire, attente validation finale, ancien statut texte « Validée ») | « Non validée » | ✅ |
| `validation_finale = 1` (attente livraison, attente réception, livrée et clôturée) | « Validée » | ✅ |
| Rejetée par le valideur final puis remise en préparation (vraie action) | « Non validée » | ✅ |
| Validation finale (vraie action) | « Validée » | ✅ |
| Cohérence avec le PDF « par service » | Même libellé, demande par demande, dans le PDF rendu | ✅ |
| Colonnes, en-têtes, téléchargement `.xlsx`, Demandeur refusé (403) | Inchangés | ✅ |

**Témoin.** Sans la correction de l'export, `test_5…` et `test_coherence…` échouent (2 échecs sur 9). Avec la correction, les 9 tests de `DemandesValideesTest` passent.

**Hors périmètre, non modifiés :**
- la vue `demandes/indexByUser.blade.php`, inutilisée ;
- les menus, droits, statuts et circuits ;
- les autres rapports et exports.

Aucune migration.

**Suite complète après harmonisation :**

| Exécution | MariaDB 10.11.14 | MySQL 8.0.46 |
|---|---|---|
| Ordre normal | **738 tests : 736 réussis**, 2 échecs historiques | **738 tests : 736 réussis**, 2 échecs historiques |
| Ordre aléatoire (graine 20261129) | 738 : 736 réussis, 2 échecs historiques | 738 : 736 réussis, 2 échecs historiques |

Échecs historiques inchangés :
- `AuthenticationTest::test_users_can_logout` ;
- `ExampleTest::test_the_application_returns_a_successful_response`.

**+1 test** par rapport au § 15.3 (737 tests).

---

## 16. Finalisation des réserves de la revue (29/11/2026)

Réserves non bloquantes relevées par la revue finale, toutes traitées. Recette locale uniquement (`gestok_test`, Chromium).

### 16.1 Protection contre les doubles chargements

**Constat confirmé avant correction.** Dans les fenêtres des demandes par agence et par département, le bouton PDF est dans le pied de fenêtre, en dehors du formulaire transmis comme déclencheur : il n'était donc pas désactivé. Avec une réponse serveur ralentie de 2 s, plusieurs clics envoyaient **3 requêtes** et le bouton restait actif.

**Correction** (`partials/public/visionneuse-pdf.blade.php`, et les deux fenêtres des demandes) :
1. **Verrou unique** dans la visionneuse : toute demande d'ouverture faite pendant un chargement est ignorée. Le verrou est levé à la fin de la requête, qu'elle réussisse, soit refusée, échoue ou subisse une coupure réseau.
2. **Option `bouton`** de `GestokPdf.ouvrir` : désigne le bouton à désactiver. Les deux fenêtres des demandes y passent leur bouton PDF (`.modal-footer .btn-danger`).

Les critères, les routes, les autorisations et le balisage ne sont pas modifiés ; seul le script change.

**Vérification :**

| Contrôle | Avant | Après |
|---|---|---|
| Demandes par agence : 1 clic, puis 2 clics forcés pendant le chargement ralenti | 3 requêtes, bouton actif | **1 requête**, bouton désactivé pendant le chargement, réactivé après |
| Après correction, même essai plus 2 clics sur le bouton **réactivé de force** : agence, département, entrées de stock | — | **1 requête** dans chaque fenêtre |
| Bouton après une erreur serveur (500) | — | Réactivé ; message « Le document n'a pas pu être chargé… » |
| Bouton après absence de données, erreur technique, coupure réseau | — | Réactivé dans les trois cas |

**Test automatisé** `VisionneusePdfTest::test_protection_contre_les_doubles_chargements` : présence du verrou, levée du verrou en fin de requête, bouton désigné dans les deux fenêtres, unicité du bouton PDF de leur pied de fenêtre.

### 16.2 Restauration des sélections Select2

**Vérifié dans le navigateur, aucun défaut constaté.** Pour chaque sélection, j'ai comparé la valeur du champ et le libellé affiché par Select2, avant l'ouverture de la visionneuse puis après sa fermeture :

| Fenêtre | Sélection | Avant | Après fermeture |
|---|---|---|---|
| Demandes par agence | Agence | `2`, « AGENCE KOUDOUGOU » | `2`, « AGENCE KOUDOUGOU » |
| Demandes par département | Département | `1`, « Département Informatique » | `1`, « Département Informatique » |
| Sorties de stock | Article | `1`, « Papier A4 » | `1`, « Papier A4 » |

Les dates sont conservées dans les 7 fenêtres. Aucune correction n'a été nécessaire.

### 16.3 Recette locale après correction (Chromium 153, `gestok_test`)

| Contrôle | Résultat |
|---|---|
| 7 états : ouverture, titre, rendu, fermeture, fenêtre d'origine rouverte, dates conservées | ✅ 7 sur 7 |
| « Demandes validées » avec données (ouverture par l'API, hors menu) | ✅ Ouvert dans la visionneuse : 1 page, titre « Demandes validées » |
| Navigation, zoom, ajustement à la page, téléchargement (sans requête supplémentaire), impression (6 pages sur 6), plein écran, fermeture | ✅ |
| Absence de données | ✅ Pas de visionneuse ; message ; bouton réactivé |
| Erreur technique, scénario contrôlé R13 | ✅ Pas de visionneuse ; message rouge sans détail ; bouton réactivé |
| Coupure réseau (variante R13) | ✅ Message « Le document n'a pas pu être chargé… » |
| Autorisations | ✅ Demandeur : message « non autorisé » dans la visionneuse, accès direct à l'adresse du PDF refusé (403). Sans session : redirection vers `/login` |
| Erreurs JavaScript | Seulement celles qui existaient déjà (`$ is not defined`, `Chart is not defined`), constatées identiques sans le lot |
| Écrans (10 captures pleine page, avant et après le correctif) | ✅ Identiques au pixel près |

**Navigateurs :** seul Chromium a été réellement testé. **Chrome, Edge, Firefox, Safari macOS et Safari iOS ne sont pas validés** ; la procédure du § 14.3 (R13 corrigé) reste à dérouler sur appareils réels.

### 16.4 Documentation actualisée

- **§ 14.3, R13 :** l'ancien scénario reposait sur N-06, aujourd'hui corrigée. Il est remplacé par un scénario contrôlé et reproductible (code R13), sans altérer les données ni le circuit. La preuve côté serveur reste apportée par les tests automatisés.
- **Passages devenus obsolètes** (§ 1.2, 6, 7, 9.1, 9.2, 11, 12, 14.1, 14.2) : marqués comme historiques, l'état actuel étant indiqué ; aucune information supprimée.
- **§ 15 :** titre « cinq sorties » ; tableau des fichiers complété (`DemandesParServiceExport`) ; ligne « hors périmètre » actualisée.
- **§ 13.2 :** option `bouton` et verrou unique documentés.
- **`tests/Feature/Consultant/A2A3EtatsMouvementsTest.php` :** commentaires N-06 actualisés, logique inchangée.
- **`docs/RAPPORT_ETATS_ET_REMPLACANTS_TEMPORAIRES.md` :** le message d'absence de données d'origine est conservé, avec le texte actuel en mise à jour.

### 16.5 Non-régression

**Cinq sorties de validation :** les tests de `DemandesValideesTest` (9) passent ; les listes de demandes validées sont identiques dans les cinq sorties (référence `validation_finale = 1`).

**Suite complète :**

| Exécution | MariaDB 10.11.14 | MySQL 8.0.46 |
|---|---|---|
| Ordre normal | **739 tests : 737 réussis**, 2 échecs historiques | **739 tests : 737 réussis**, 2 échecs historiques |
| Ordre aléatoire (graine 20261129) | 739 : 737 réussis, 2 échecs historiques | 739 : 737 réussis, 2 échecs historiques |

**Échecs historiques**, avec les mêmes messages qu'avant le lot :
- `AuthenticationTest::test_users_can_logout` (redirection attendue vers `http://localhost`) ;
- `ExampleTest` (page d'accueil en 404).

**+1 test** par rapport au § 15.4 (738).

**Non modifiés :**
- menus, rôles, permissions, statuts, circuit ;
- cast `validation`, `indexByUser` ;
- base de données (aucune migration).

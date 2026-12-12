# GESTOK — Audit et correction globale des états PDF et Excel

Branche de travail locale : `feature/etats-stock-cmup` (créée depuis `feature/evolution-module-demandes`, `936ab95`).
`main` (`123d6c1`) et `develop` (`5d0aaf4`) n'ont pas été touchées. **Aucun commit, push, fusion ni déploiement n'a été effectué.**
Tous les essais ont été faits sur la base locale `gestok_test` (`phpunit.xml` : `APP_ENV=testing`, `DB_DATABASE=gestok_test` forcé), avec des données fictives. Aucune donnée de production n'a été lue ni modifiée.

> Remarques préalables
> - Les « quatre captures jointes » mentionnées dans la demande ne sont pas parvenues dans l'environnement de travail. L'audit s'appuie sur le code et sur un jeu de démonstration reproduisant les cas signalés (zéros de CMUP et de VALEUR, dates ISO, ordre des catégories).
> - Le rapport d'audit général précédent (`docs/RAPPORT_AUDIT_GENERAL_PRE_PRODUCTION.md`) n'avait jamais été commité : il a été perdu avec l'ancien environnement et n'est pas présent dans cette copie.
> - Ce rapport intègre la **revue finale** (anomalies R-01 à R-17) et la **décision R-03** (gel du coût du stock initial) : voir la section 11.

---

## 1. Inventaire des états

Toutes les routes des états sont protégées par `can:voir-etats` (droits inchangés).

| État | Contrôleur | Vue PDF | Export Excel | Dans le menu |
|---|---|---|---|---|
| Stocks en quantité | `EtatStockController::exportPdf / exportExcel` | `etats.stocks.etat_periode` | `EtatStockExport` | oui |
| Stock valorisé | `EtatStockController::exportPdfValorise / exportExcelValorise` | `etats.stocks.etat_valorise` | `EtatStockValoriseExport` | oui |
| Entrées de stock | `Etats\EtatMouvementStockController` | `etats.stocks.entrees_stock` | `EtatEntreeStockExport` | oui |
| Sorties de stock (filtre article) | idem | `etats.stocks.sorties_stock` | `EtatSortieStockExport` | oui |
| Stock final | idem | `etats.stocks.stock_final` | `EtatStockFinalExport` | oui |
| Demandes par agence | `Etats\EtatDemandeController` | `etats.demandes.demandes_par_agence` | `DemandesParAgenceExport` | oui |
| Demandes par département | idem | `etats.demandes.demandes_par_departement` | `DemandesParDepartementExport` | oui |
| Demandes validées | idem | `etats.demandes.demandes_validees` | `DemandesValideesExport` | non (lien en commentaire) |
| Demandes par service | idem | `etats.demandes.demandes_par_service` | `DemandesParServiceExport` | non |
| Stock par article | `Etats\EtatArticleController` | `etats.articles.stock_par_article` | `StockParArticleExport` | non |

La fiche article (`articles/show`) affiche aussi le « Coût Moyen Pondéré » (accesseur `Article::cmp`) et, désormais, le coût du stock initial. La copie `articles/Others/show`, référencée nulle part, est maintenue alignée.

## 2. Anomalies constatées

Mesurées sur le jeu de démonstration (10 articles, 4 catégories, 2 agences, 4 demandes clôturées), avant correction :

| N° | État(s) | Anomalie | Nature |
|---|---|---|---|
| A1 | demandes agence / département, stock final, valorisé, sorties, fiche article | **CMP = 0 et VALEUR = 0 (ou vide en Excel) malgré des quantités accordées positives** : Stylo bleu (stock initial 100 à 150), stylo à bille rouge (50 à 175). | **calcul** |
| A2 | idem | CMP non daté : la moyenne de **toutes** les entrées depuis l'origine, y compris postérieures à la période (Toner : 1 500 appliqué à une livraison de mars, alors que le CMUP était alors de 1 000). | **calcul** |
| A3 | idem | CMP non permanent : les sorties intermédiaires sont ignorées (Toner 10 à 1 000, sortie de 5, puis 10 à 2 000 : 1 500 au lieu de 1 666,67 ; Ramette : 3 000 au lieu de 2 833,33). | **calcul** |
| A4 | demandes | VALEUR = quantité accordée × CMP **actuel**, et non au moment de la livraison. | **calcul** |
| A5 | stock final | Pas de colonne CMUP ; pas de regroupement par catégorie ; pas de total. | présentation |
| A6 | entrées | Les entrées sans prix étaient **exclues** (lignes perdues, quantités fausses). | calcul (données perdues) |
| A7 | sorties | Les sorties d'un article sans entrée valorisée étaient **valorisées à 0** : l'ancien CMP renvoyait 0, jamais null, donc le filtre `cmp === null` n'excluait aucune ligne (correction du rapport initial, qui parlait d'exclusion). | **calcul** |
| A8 | demandes | Catégories triées par `ksort` (sensible à la casse : « Fournitures » avant « consommables ») ; aucun tri en Excel ; articles triés par date ; ordre des agences différent entre PDF et Excel. | classement |
| A9 | tous | `strtoupper` sur de l'UTF-8 : « SIèGE », « ÉCLAIRAGE » mal capitalisés. | présentation |
| A10 | stock final, entrées, sorties, demandes, validées, par service | Dates affichées au format ISO (« 2026-06-30 ») en PDF ; chaînes de texte ISO en Excel (ni triables ni filtrables comme dates). | dates |
| A11 | tous | Titres hétérogènes : `h3` sans-serif ou `h2` DejaVu, tailles 11 à 12 px, libellés sans accents (« ETAT VALORISE »), période intégrée au titre Excel. | titres |
| A12 | demandes (Excel) | Pas de colonne N° DEMANDE alors que le PDF l'a ; valeurs nulles affichées vides ; requête dupliquée entre contrôleur et export ; colonnes de largeur par défaut (textes coupés). | cohérence |
| A13 | stock par article | Colonne « Désignation » **vide** en PDF et Excel (`$article->designation` n'existe pas, la colonne est `libelle`). | calcul (donnée absente) |
| A14 | états de stock | `continue` placé après l'ajout de la ligne (sans effet) ; N+1 requêtes (jusqu'à 3 calculs de CMP par ligne). | code |
| A15 | stock en quantité | En-tête « INTITULÉ ARTICLE » demandé en « INTITULÉ ». | libellé |

## 3. Causes racines

1. **`Article::getCmpAttribute`** (cause de A1 à A4 et A7) : moyenne pondérée des seuls mouvements `ENTREE` valorisés, sur tout l'historique.
   - Le **stock initial** de la fiche n'est jamais un mouvement d'entrée : un article approvisionné uniquement par son stock initial n'avait aucune entrée, d'où `return 0`. **C'est la cause des zéros** : une anomalie de calcul, pas d'affichage.
   - Aucune date de référence : une entrée de juin modifiait la valeur d'une livraison de mars.
   - Aucune prise en compte des sorties entre deux entrées (pas un CMUP permanent).
2. **Chaque état recalculait ses propres données** (contrôleur pour le PDF, export pour l'Excel, parfois la vue elle-même) : tris, totaux, libellés et filtres divergeaient (A8, A12).
3. **Formatage de dates absent** : valeurs brutes de la base (`Y-m-d`) affichées telles quelles (A10).
4. **Aucune feuille de style commune** aux états (A11).
5. **Filtre `continue` sur prix absent** dans l'état des entrées (A6).
6. **Prix de la fiche utilisé à double titre** (révélé par la revue, R-03) : le `prix_unitaire` de l'article, modifiable à tout moment, servait à la fois de prix actuel et de coût du stock initial. Toute modification revalorisait rétroactivement l'historique.

Chaîne du CMUP auditée :
- `articles` (stock initial, prix unitaire, `created_at`) ;
- réception de commande (`ENTREE`, `prix_unitaire` de `article_commande`, date de réception saisie) ;
- livraison de demande (`SORTIE`, origine `DEMANDE`, `source_id`) ;
- mise au rebut (`REBUT`, origine `MISE_AU_REBUT`, date saisie) ;
- fenêtre « Stock » (`ArticleController::update`), qui modifie prix, stock initial et stock disponible **sans mouvement**.

Le type `AJUSTEMENT` existe dans l'énumération mais n'est créé par aucun écran ; l'origine `INVENTAIRE` n'est jamais produite. Aucun CMUP n'est stocké : il est recalculé à l'affichage.

## 4. Corrections

Principe : **un seul calcul par donnée, partagé par le PDF, l'Excel et la fiche article** (dossier `app/Etats/`).

| Fichier | Rôle |
|---|---|
| `app/Etats/Valorisation.php` | CMUP permanent daté ; état (CMUP et cause d'indétermination) à une date, à un instant, ou juste avant chaque mouvement ; valeur de chaque mouvement ; limites des lignes affichées ; règle unique du stock initial compté (`stockInitialCompte`). |
| `app/Stock/CoutStockInitial.php` | Coût du stock initial (R-03) : statut, gel, correction exceptionnelle. |
| `app/Etats/EtatsStock.php` | Données des 5 états de stock. Règles de quantité **inchangées**. Quatre requêtes en tout (articles, catégories, mouvements lus une seule fois et partagés avec la valorisation, existence de mouvements). |
| `app/Etats/EtatsDemandes.php` | Périmètre **inchangé** des demandes par agence / département ; requête unique pour PDF et Excel ; valorisation des lignes livrées. |
| `app/Etats/EtatsArticles.php` | Stock par article (périmètre inchangé), tri, règle « Critique / Disponible » existante. |
| `app/Etats/Classement.php` | Tri alphabétique français réutilisable (section 6) ; contrôle explicite de l'extension `intl`. |
| `app/Etats/Presentation.php` | Regroupement par catégorie, totaux (partiels signalés), limites portées par les lignes. |
| `app/Etats/FormatEtat.php` | Dates jj/mm/aaaa, période, montants, CMUP, quantités (cellule vide si non renseignée). |
| `app/Exports/Etats/FeuilleEtat.php`, `FeuilleDemandes.php` | Mise en forme Excel commune : titre, en-têtes, catégories et totaux **sans fusion** dans les données, filtre automatique, vraies dates, notes. |
| `resources/views/etats/pdf/{styles,entete,notes}.blade.php` | Styles, en-tête (logo, titre, période) et note des limites communs aux PDF. |
| `resources/views/etats/demandes/partials/par_entite.blade.php` | Corps commun des demandes par agence / département. |

**Règle de CMUP retenue (CMUP permanent)**
- **Position d'ouverture :** stock initial de la fiche, à compter de la création de l'article (même règle que les quantités), valorisé au **coût du stock initial** (section 11.2), et non plus au prix actuel de la fiche.
- **Entrée valorisée :** CMUP = (stock × CMUP + quantité × prix d'entrée) / (stock + quantité).
- **Sorties et mises au rebut :** elles ne modifient pas le CMUP et sont valorisées au CMUP applicable juste avant elles. Une entrée postérieure n'a aucun effet.
- **Valeur d'un mouvement :** variation de la valeur du stock arrondie au franc (valeur après − valeur avant, chacune égale à quantité × CMUP arrondie). D'où, exactement : **stock de début + entrées − sorties = stock de fin**, au franc près. Pour un prix entier, la valeur d'une entrée vaut exactement quantité × prix ; sinon l'écart est au plus de 1 franc.
- **CMUP non déterminable** (affiché « — ») si un coût manque (stock initial sans coût, coût initial à régulariser, entrée sans prix), jusqu'au retour du stock à zéro, avec sa cause. **Aucun prix de substitution n'est inventé.**
- **Affichage :** le CMUP a 2 décimales ; les valeurs sont calculées sur le CMUP exact, puis arrondies au franc.
- **Alternative écartée :** un CMUP de période. Le CMUP permanent est le seul qui donne la valeur exacte d'une sortie au jour où elle a lieu. Le cas de référence (10 à 1 000 puis 10 à 2 000 = 1 500, et 3 unités = 4 500) est satisfait.

**Par état**
- **Stock final :** quantité = stock disponible à la date de fin ; CMUP à cette date ; VALEUR = quantité × CMUP ; regroupement « CATÉGORIE : … », total par catégorie et total général. Règle existante conservée : un article jamais paramétré (sans prix) et sans stock n'apparaît pas.
- **Stock valorisé :** début au CMUP de la veille, fin au CMUP de la date de fin, entrées et sorties à la valeur de chaque mouvement. L'équilibre début + entrées − sorties = fin est exact. Totaux par catégorie et général.
- **Entrées :** les entrées sans prix sont **conservées** (quantité exacte, valeur « — », total signalé partiel).
- **Sorties :** valeur de chaque sortie (CMUP applicable à cet instant) ; regroupement catégorie puis article (« INTITULÉ : … », comme avant).
- **Demandes par agence et par département :**
  - VALEUR = valeur de la sortie de livraison d'origine DEMANDE (quantité livrée au CMUP du moment). Une sortie par ligne, dans l'ordre des lignes, sans double comptage si une demande contient deux fois le même article.
  - Livraisons antérieures à la traçabilité des origines : quantité accordée (à défaut demandée, règle de livraison existante), au CMUP de l'instant de livraison journalisé ; sans horodatage, au CMUP de fin de journée, signalé si une entrée a eu lieu le même jour.
  - VALEUR = NB ACCORDÉ × CMUP quand la quantité accordée est renseignée. Si elle est vide, la cellule reste vide (PDF et Excel) et la valeur porte sur la quantité demandée, effectivement livrée.
- **Fiche article :** `Article::cmp` délègue au même calcul (CMUP du jour, une seule fois par page) ; « non déterminable » au lieu d'un faux 0,00. Le coût du stock initial et son statut sont affichés.
- **Stock par article :** désignation = `libelle` ; tri par catégorie puis intitulé.

## 5. Nouvelles colonnes et lignes

| État | Ajout | Justification |
|---|---|---|
| Stock final (PDF et Excel) | colonne **CMUP** (DATE \| INTITULÉ \| QUANTITÉ \| CMUP \| VALEUR) ; lignes catégorie, totaux par catégorie, total général | exigence explicite |
| Stock valorisé | lignes catégorie, totaux par catégorie et total général | exigence de regroupement et de total exact |
| Entrées, sorties | lignes catégorie, totaux de valeur par catégorie et total général | idem |
| Demandes par agence / département | Excel : colonne **N° DEMANDE** (présente dans le PDF) ; PDF et Excel : **TOTAL GÉNÉRAL** ; « TOTAL CATÉGORIE » suivi du nom de la catégorie | cohérence PDF/Excel, total exact |
| Tous | note « Limites des données » sous le tableau, construite **uniquement** à partir des lignes affichées | ne jamais inventer de valeur, ne rien citer à tort |
| Fiche article | coût du stock initial, statut, journal des corrections ; formulaire de correction (permission dédiée) | décision R-03 |

Colonnes renommées : « CMP » devient « **CMUP** » ; « INTITULÉ ARTICLE » devient « **INTITULÉ** » (stock en quantité) ; libellés accentués.
**Aucune colonne n'a été supprimée.** L'état en quantité ne reçoit aucune colonne de valorisation.
Exception justifiée : les exports Excel « demandes validées » et « par service » gardent exactement leurs colonnes, sans N° DEMANDE. Elles sont fixées par les tests existants (`DemandesValideesTest`), non modifiés.

## 6. Règles de classement

`App\Etats\Classement` : `Collator('fr_FR')` (extension PHP `intl`, déclarée et contrôlée : section 11.3), force secondaire, collation numérique.
- **Casse :** insensible (« agrafeuse », « Article », « Ecran » mêlés alphabétiquement).
- **Accents :** « Éclairage » est classé à E ; à libellé égal hors accents, la forme sans accent précède.
- **Nombres naturels :** « Article 9 » avant « Article 10 ».
- **Stabilité :** départage par ordre binaire puis par ordre d'origine.
- **Ordre :** catégorie, puis article, puis date, puis n° de demande ou de mouvement. « Sans catégorie » toujours en dernier (cas théorique : `categorie_id` est obligatoire en base). Agences et départements triés de même, « Sans agence » ou « Sans département » en dernier.
- **Majuscules :** `mb_strtoupper` (« SIÈGE »).

## 7. Dates et titres

**Dates**
- PDF : `jj/mm/aaaa` partout, période « DU jj/mm/aaaa AU jj/mm/aaaa ».
- Excel : vraies dates (numéro de série) au format `dd/mm/yyyy`, triables et filtrables. Chaque tableau a un **filtre automatique** sur sa ligne d'en-têtes, et aucune cellule n'est fusionnée dans les données.

**Titres**
- PDF : même style partout (DejaVu Sans 14 px, gras, centré sur la page, noir, majuscules accentuées), sur une ligne et deux au maximum, période en dessous.
- Excel : titre seul en A3 (Calibri 14 gras, centré) et période en A4.

**Identité visuelle conservée**
- Logo BSIC : même fichier, 100 px, centré dans une colonne de 20 %. Les trois états hors menu reçoivent l'en-tête commun.
- Marges DomPDF par défaut et pied de page inchangés.
- Fonds d'en-têtes de colonnes repris état par état (`#ddd`, `#eeeeee`, aucun).
- Bordures noires de 1 px ; lignes agence et catégorie `#f2f2f2` ; totaux `#dcebff` et `#a6cdff` (couleurs existantes des demandes).
- Excel : aucun fond ajouté (sauf le gris `D9D9D9` d'origine du message « aucune donnée »). Les lignes de section et de total gardent l'aspect d'une fusion (libellé qui déborde, sans bordure intérieure) sans en être une.
- Changement de police : les PDF de stock et de demandes passent de « sans-serif » (Helvetica) à DejaVu Sans, nécessaire à l'uniformité et à l'affichage de « — » et des accents.

## 8. Tests

Nouveaux tests (aucun test existant supprimé, modifié ni désactivé) :

| Fichier | Tests | Couverture |
|---|---|---|
| `tests/Feature/Etats/ValorisationCmupTest.php` | 9 | 1 500 et 4 500 ; CMUP permanent 1 666,67 et sorties au CMUP applicable ; plusieurs périodes ; stock initial valorisé ; article sans coût ; stock nul puis reprise ; entrée sans prix ; demandes valorisées en PDF et Excel ; même article sur deux lignes ; livraison antérieure à la traçabilité |
| `tests/Feature/Etats/ClassementEtatsTest.php` | 3 | casse, accents, désignations proches, stabilité ; ordre identique en PDF et Excel ; demandes sans perte ni doublon |
| `tests/Feature/Etats/PresentationEtatsTest.php` | 7 | titres en PDF et Excel (10 états) ; aucune date ISO ; vraies dates Excel ; colonnes et totaux du stock final ; « INTITULÉ » ; totaux valorisés ; 40 catégories |
| `tests/Feature/Etats/CoutStockInitialTest.php` | 6 | R-03 : provisoire puis gel au premier mouvement ; prix actuel sans effet sur l'historique ; modification ordinaire refusée ; correction autorisée, motivée, journalisée (refus sans permission ou sans motif) ; article antérieur « à régulariser » sans valeur inventée, état et régularisation par commande ; stock initial déclaré tardivement ; fiche article selon la permission |
| `tests/Feature/Etats/CorrectionsRevueEtatsTest.php` | 8 | R-01 `intl` déclarée et contrôlée ; R-02 cellule vide ; R-04 note des lignes affichées ; R-05 aucune fusion dans les données et filtre automatique (10 exports) ; R-06 équilibre exact ; R-12 même réponse PDF/Excel ; R-13 instant de livraison ; R-11 et R-14 intitulés longs et libellés de total |
| `tests/Feature/Etats/OutilsEtats.php` | — | outils communs |

Résultats sur `gestok_test` :

| Exécution | Tests | Réussis | Échecs | Assertions |
|---|---|---|---|---|
| Commit d'origine `936ab95` (copie extraite hors worktree) | 878 | 876 | 2 | 5 919 |
| Après la première correction (revue) | 897 | 895 | 2 | 6 286 |
| **Final (après corrections de revue et R-03)** | **911** | **909** | **2** | **6 453** |

- Les 2 échecs sont **les mêmes** à chaque exécution, et préexistants : `AuthenticationTest::test_users_can_logout` et `ExampleTest::test_the_application_returns_a_successful_response`.
- 911 = 878 existants + 33 nouveaux. Aucune assertion existante n'a disparu.
- Tests ciblés (états, visionneuse, stock, articles, correctifs) : 389 réussis.
- Migration contrôlée sur `gestok_test` : application, retour arrière, réapplication.

## 9. Captures

Dossier `docs/etats-captures/` : 22 captures, `*_avant.png` (code d'origine) et `*_apres.png` (version finale), sur le même jeu de démonstration.
- PDF : `pdftoppm`.
- Excel : rendu HTML de PhpSpreadsheet capturé par Chromium. Le rendu reproduit Excel : largeurs de colonnes du fichier, seules les bordures réelles, texte qui ne déborde que sur une cellule vide. Seule la langue d'affichage diffère : « 75,000.00 » dans la capture correspond à « 75 000,00 » dans un Excel en français (format `#,##0.00`).

| Fichier | Contenu |
|---|---|
| `stock_final_pdf_*`, `stock_final_excel_*` | DATE \| INTITULÉ \| QUANTITÉ \| CMUP \| VALEUR, catégories, totaux, dates |
| `stock_quantite_pdf_*`, `stock_quantite_excel_*` | INTITULÉ, catégories triées |
| `demandes_agence_pdf_*`, `demandes_agence_excel_*` | CMUP et valeurs non nulles, SIÈGE, N° DEMANDE en Excel, total général ; avant : colonnes étroites, dates ISO, valeurs vides |
| `demandes_departement_pdf_*`, `demandes_departement_excel_*` | idem par département |
| `stock_valorise_pdf_*`, `entrees_pdf_*`, `sorties_pdf_*` | titres et dates uniformes, totaux, libellés de total élargis |

Valeurs de contrôle (au 30/06/2026, inchangées par les corrections de revue, prix entiers) :
- Ramette 45 × 2 833,33 = 127 500 (avant : 135 000) ;
- Toner 12 × 1 666,67 = 20 000 (avant : 18 000) ;
- Stylo bleu 80 × 150 = 12 000 (avant : 0) ;
- stock final 711 300 = fin du stock valorisé (73 750 + 865 000 − 227 450).

## 10. Limites historiques restantes

1. **Coûts initiaux à régulariser (conséquence voulue de R-03).** Après déploiement, tout article qui a un stock initial **et** des mouvements antérieurs n'a pas de coût initial certain. Sa valorisation est « non déterminable » (« — », totaux marqués « * », note explicative) tant que le stock initial n'est pas épuisé puis réapprovisionné, ou que le coût n'est pas régularisé. Les quantités ne changent pas. Les montants affichés auparavant pour ces articles reposaient sur le prix actuel de la fiche, peut-être modifié depuis. Procédure : section 11.2.
2. **Date du stock initial :** pas de date propre ; il est compté à partir de la création de l'article (`created_at`), comme la règle de quantité existante.
3. **Prix manquants :** un stock initial sans coût ou une entrée sans prix rend le CMUP non déterminable jusqu'au retour du stock à zéro. Rien n'est estimé.
4. **Ajustements et inventaires hors mouvements :**
   - la fenêtre « Stock » peut modifier le stock disponible (et le stock initial) **sans mouvement**. Les états, qui partent du stock initial et des mouvements, ne voient pas ces écarts (comportement préexistant, inchangé) ;
   - aucun mouvement `AJUSTEMENT` n'est produit ; s'il en apparaissait, il serait ignoré et signalé.
5. **Livraisons anciennes sans sortie rattachée :** valorisées à l'instant journalisé. Sans horodatage, la valeur est prise en fin de journée et signalée si une entrée a eu lieu le même jour.
6. **Réceptions antidatées :** la date de réception est saisie ; une réception antidatée modifie à juste titre le CMUP des sorties postérieures à cette date, donc les états déjà imprimés.
7. **Données passées :** les valeurs des états antérieurs changent, puisque l'ancien CMP était faux. C'est voulu.
8. **États hors menu** (validées, par service, stock par article) : pas de période ni de CMUP. L'export « validées » ne reçoit pas de N° DEMANDE (colonnes figées par les tests existants).
9. **Arrondis :** le CMUP affiché est arrondi à 2 décimales. Quantité × CMUP affiché peut différer d'un franc de la VALEUR, calculée sur le CMUP exact. Pour un prix non entier, la valeur d'une entrée peut différer d'un franc de quantité × prix.
10. **Excel :** le filtre automatique couvre les lignes de section et de total. Trier toute la plage les mélange aux lignes de détail ; le filtre reste l'usage recommandé.
11. **Dépendances :** `composer audit` signale des avis de sécurité sur 3 paquets existants, sans lien avec ces corrections. À traiter séparément.

## 11. Revue finale et décision R-03

### 11.1 Anomalies de la revue et corrections

| Réf. | Gravité | Anomalie | Correction |
|---|---|---|---|
| R-01 | Élevée | Extension `intl` requise mais non déclarée | `"ext-intl": "*"` dans `composer.json` (empreinte de `composer.lock` resynchronisée, aucune version changée) ; message explicite si absente ; commande `php artisan gestok:verifier-prerequis` (code retour non nul si une extension manque) |
| R-02 | Moyenne | NB ACCORDÉ vide affiché « 0 » dans le PDF | cellule vide (`FormatEtat::quantite(null)`), comme l'Excel |
| R-03 | Moyenne | Coût d'ouverture lié au prix actuel de la fiche | coût du stock initial figé (11.2) |
| R-04 | Moyenne | Note des limites surdéclarée | note construite à partir des causes portées par les lignes affichées (et des anomalies des seuls articles affichés, dans la période) |
| R-05 | Moyenne | Fusions dans les données Excel, aucun filtre | aucune fusion dans les données (libellés qui débordent, bordures intérieures retirées) ; filtre automatique sur les 10 exports |
| R-06 | Mineure | Équilibre du valorisé à l'arrondi près | valeur de chaque mouvement = variation de la valeur du stock : équilibre exact, cohérent avec les états des sorties et du stock final |
| R-07 | Mineure | Rapport : A7 inexacte | corrigée (section 2) |
| R-08 | Mineure | Rapport : imprécisions | corrigées (requêtes, quantité accordée vide, référence mesurée, rendu des captures) |
| R-09 | Mineure | Mouvements lus deux fois ; CMUP calculé deux fois dans la fiche | mouvements lus une fois et partagés ; CMUP calculé une fois par fiche |
| R-10 | Mineure | Règle du stock initial codée à trois endroits ; code mort | règle unique `Valorisation::stockInitialCompte` (`GenereEtats::stockInitialPertinent` y délègue) ; `connaitMouvement` supprimée |
| R-11 | Mineure | Excel : intitulés et notes tronqués | renvoi à la ligne des colonnes de texte ; notes sans fusion ni renvoi (entièrement lisibles) |
| R-12 | Mineure | Demande sans ligne : PDF refusé, Excel produit | même critère (lignes à présenter) pour les deux formats ; l'Excel réutilise l'état déjà calculé |
| R-13 | Mineure | CMUP de repli en fin de journée | instant de livraison journalisé (journal des demandes) ; sans horodatage, fin de journée signalée si une entrée a eu lieu le même jour |
| R-14 | Mineure | Libellés de total sur 2 lignes (valorisé) | libellé étendu sur la colonne de quantité vide qui suit |
| R-15 à R-17 | Information | Rendu des captures ; sorties et rebuts ; ajustements hors mouvements | captures fidèles à Excel ; limites documentées (section 10) |

### 11.2 Décision R-03 : coût du stock initial figé

**Analyse de l'existant.** L'article n'avait qu'un `prix_unitaire`, modifiable à tout moment par la fenêtre « Stock » (avec le stock initial et le stock disponible), sans historique. Il servait de prix actuel et de coût du stock initial : modifier le prix revalorisait rétroactivement toutes les sorties (essai : une sortie de février passait de 3 000 à 6 000 après une modification du prix de 150 à 300).

**Mise en œuvre.**
1. **Migration additive** `2026_12_12_000001_figer_le_cout_du_stock_initial` :
   - colonnes nullables `articles.cout_stock_initial` et `articles.cout_stock_initial_fige_le` ;
   - table `corrections_cout_stock_initial` (ancien et nouveau coût, ancienne date de gel, motif, origine, auteur, date) ;
   - **aucune donnée existante modifiée**, retour arrière possible.
2. **Distinction claire :** `prix_unitaire` reste le prix actuel de la fiche, librement modifiable. `cout_stock_initial` est le coût de valorisation du stock initial.
3. **Statuts** (`App\Stock\CoutStockInitial`) :
   - *provisoire* : aucun mouvement, coût = prix actuel, car le stock initial n'a encore jamais été valorisé ;
   - *figé* ;
   - *à régulariser* : mouvements antérieurs à la règle ;
   - *sans objet* : pas de stock initial.
4. **Gel :**
   - au **premier mouvement de stock** (événement de création de `MouvementStock`, dans la transaction de l'opération), le prix de la fiche est copié en base, de façon atomique, dans le coût figé ;
   - un stock initial déclaré après des mouvements (paramétrage tardif) est figé au prix déclaré en même temps ;
   - un nouveau mouvement sur un article *à régulariser* ne fige **pas** son coût : ce serait un coût inventé.
5. **Modification ordinaire interdite :** la fenêtre « Stock » ne touche jamais le coût figé, et toute tentative applicative est refusée (garde du modèle `Article`).
6. **Correction exceptionnelle :**
   - permission dédiée `corriger-cout-stock-initial`, ajoutée au seeder et attribuée au seul rôle SuperAdmin (via « toutes les permissions ») ;
   - motif obligatoire (10 caractères au moins) ;
   - journal en ajout seul (modification et suppression refusées) ;
   - à l'écran (fiche article, formulaire visible avec la permission) ou par commande.
7. **Aucune ancienne sortie n'est recalculée au prix actuel :** les valeurs historiques reposent sur le coût figé, ou sont « non déterminables ».

**Conséquences examinées.**
- Aucun CMUP n'est stocké : rien à migrer.
- Pour les articles créés ou paramétrés après déploiement, les valeurs sont identiques à la version précédente, tant que le prix de la fiche n'est pas modifié après le premier mouvement. Ensuite elles restent stables, ce qui est l'objectif.
- Entrées, sorties et demandes historiques : mêmes quantités. Les valeurs des articles *à régulariser* deviennent « non déterminables » jusqu'à régularisation (limite 10.1).
- Cohérence PDF/Excel : même source, vérifiée par les tests.

**État des données concernées et procédure de régularisation.**
1. Après déploiement, lancer l'état, en lecture seule :

   ```bash
   php artisan gestok:stock:couts-initiaux --csv=couts_initiaux.csv
   ```

   L'option `--tous` liste aussi les coûts figés et provisoires. Exemple sur le jeu fictif, avec deux articles simulés comme antérieurs : « Ramette A4 — À régulariser — prix actuel (à vérifier) 2 500,00 — premier mouvement 02/04/2026 — 3 mouvements ».
2. Pour chaque article, rechercher le coût réel du stock initial dans les pièces (bon de commande, inventaire d'ouverture, décision de gestion). Le « prix actuel » n'est qu'une valeur candidate **à vérifier**.
3. Faire enregistrer la régularisation par un compte SuperAdmin, à l'écran (fiche article) ou par commande :

   ```bash
   php artisan gestok:stock:couts-initiaux --article=ID --cout=MONTANT --motif="Pièce justificative" --par=courriel --confirmer
   ```

   - Sans `--confirmer`, la commande simule et n'écrit rien.
   - Avec `--inconnu`, l'absence de coût est actée explicitement : le statut passe à figé, la valorisation reste non déterminable, et l'acte est tracé.
4. Relancer l'état jusqu'à ce qu'il ne liste plus aucun article.

**Déploiement (à décider, rien n'a été déployé).** Exécuter la migration, puis rejouer le seeder des rôles (idempotent) pour créer la permission. Lancer `php artisan gestok:verifier-prerequis` et `composer check-platform-reqs`, puis produire l'état des coûts initiaux.

### 11.3 Fichiers de la livraison

- **Modifiés (34) :**
  - 10 exports Excel ;
  - contrôleurs des états, `ArticleController` (gel au paramétrage tardif), `GenereEtats` ;
  - modèles `Article` et `MouvementStock` ;
  - `routes/web.php` (route de correction, permission dédiée), seeder des rôles ;
  - `composer.json` et `composer.lock` ;
  - 10 vues d'états, 2 fiches article.
- **Nouveaux :**
  - `app/Etats/` (7 classes), `app/Stock/CoutStockInitial.php`, `app/Models/CorrectionCoutStockInitial.php`, `app/Http/Controllers/CoutStockInitialController.php` ;
  - commandes `gestok:stock:couts-initiaux` et `gestok:verifier-prerequis` ;
  - la migration ;
  - vues partielles (`etats/pdf`, `etats/demandes/partials`, `articles/partials`) ;
  - 6 fichiers de tests ;
  - ce rapport et les captures.

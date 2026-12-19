# GESTOK : module Inventaire, guide fonctionnel et technique

Date : 15-12-2026, mis à jour le 16-12-2026 (corrections finales C-A à C-D, DM-4, I-07 : voir `docs/RAPPORT_CORRECTIONS_FINALES_INVENTAIRE.md`). Référence : `docs/REEVALUATION_STOCK_INVENTAIRE_FEUILLE_DE_ROUTE.md` (version 2) et `docs/RAPPORT_H1_DIAGNOSTIC_STOCK.md`.

---

## Partie A : guide fonctionnel

### A.1 À quoi sert le module

Le module compare le **stock physique** compté au stock connu de GESTOK. Il corrige ensuite les écarts par des mouvements d'**ajustement** tracés, validés par une personne distincte du contrôleur.

GESTOK connaît deux stocks pour chaque article (rapport H1). L'inventaire affiche les deux :

| Stock | Origine | Rôle dans l'inventaire |
|---|---|---|
| **Stock théorique (registre)** | Stock initial + entrées − sorties − rebuts ± ajustements d'inventaire | Référence de l'écart physique |
| **Stock opérationnel (disponible)** | `articles.stock_disponible` | Affiché ; il suit les ajustements ; il n'est jamais réaligné en silence |

- **Écart physique** = quantité physique − stock théorique. Un écart positif est un **surplus**, un écart négatif un **manque**, un écart nul signifie que l'article est **conforme**.
- **Écart disponible / registre** = stock opérationnel − stock théorique, au moment du comptage. C'est l'anomalie historique décrite dans le rapport H1.

### A.2 Rôles

| Rôle | Permission | Peut |
|---|---|---|
| **ControleurStock** | `gerer-inventaires` | Créer un inventaire (général ou partiel), choisir la période, sélectionner les articles, compter, corriger, motiver les écarts, demander un réalignement de projection, soumettre, reprendre après un rejet, abandonner (Brouillon, En comptage, Rejeté). Il agit sur **tous** les inventaires non clos, y compris ceux d'un collègue (C-C), et consulte ses inventaires clos |
| **ValidateurInventaire** | `valider-inventaires` | Consulter les inventaires à valider, rejetés et validés ; examiner les quantités, les écarts et les explications ; valider ; rejeter avec un motif. **Ne modifie jamais une quantité** |
| Gestionnaire, Consultant | (rôles existants) | Consulter les **inventaires validés**, en lecture seule |

Règles :
- Les rôles sont cumulables avec tout autre rôle.
- L'Admin ou le SuperAdmin les attribue **explicitement**, dans la fiche utilisateur. Aucun utilisateur, SuperAdmin compris, ne les reçoit automatiquement.
- Le rôle **et** la permission sont exigés côté serveur.
- **Non-auto-validation :** quiconque a participé à un inventaire (création, ajout ou retrait d'articles, saisie, correction, motif, demande de régularisation, soumission, reprise) ne peut ni le valider ni le rejeter.

### A.3 Périmètres de consultation

- **ControleurStock** : **tous les inventaires non clos** (Brouillon, En comptage, À valider, Rejeté), sur lesquels il peut intervenir (C-C). Pour les inventaires clos (validés ou abandonnés), la règle existante s'applique : ceux qu'il a créés, renseignés (au moins une quantité saisie ou corrigée) ou soumis.
- L'auteur réel de chaque opération est conservé : `compte_par` et `compte_le` sur la ligne, `effectue_par` et `auteur` dans le journal. La fiche liste les **intervenants GESTOK**.
- **Participer n'est pas décider** : toute personne ayant participé, même par une seule saisie, ne peut ni valider ni rejeter l'inventaire, même si elle a aussi le rôle ValidateurInventaire.
- **ValidateurInventaire** : les inventaires à valider, rejetés et validés.
- **Gestionnaire et Consultant** : les inventaires validés.

Hors de son périmètre, un utilisateur reçoit un accès refusé (403), même par une adresse saisie directement.

### A.4 Cycle de vie

```
Brouillon ──démarrer──► En comptage ──soumettre──► À valider ──valider──► Validé (définitif)
                              ▲                          │
                              └──reprendre── Rejeté ◄─rejeter (motif obligatoire)

Abandon (motif obligatoire) possible depuis Brouillon, En comptage ou Rejeté → Abandonné (définitif).
Interdit en « À valider » (DM-4) : le validateur doit d'abord rejeter l'inventaire avec un motif.
```

| Statut | Possible | Impossible |
|---|---|---|
| Brouillon | Ajouter ou retirer des articles (inventaire partiel), modifier l'en-tête, démarrer, abandonner | Saisir |
| En comptage | Saisir, corriger, motiver ; ajouter ou retirer des articles non comptés (partiel) ; modifier la période ; soumettre ; abandonner | — |
| À valider | Valider ou rejeter (validateur) | Toute saisie ; **abandon** (DM-4) |
| Rejeté | Reprendre le comptage ; abandonner | Saisir avant la reprise |
| Validé | Consulter | Toute modification ou suppression |
| Abandonné | Consulter | Reprendre, modifier, supprimer |

Un inventaire n'est jamais supprimé.

### A.5 Constitution

- **Général** : tous les articles actifs, plus les articles archivés qui ont encore du stock (disponible ou registre non nul). Les articles archivés sans stock sont exclus.
- **Partiel** : les articles choisis par le contrôleur, parmi les articles actifs ou archivés avec stock. La sélection se fait à la création, puis s'ajuste avant la soumission. Une ligne déjà comptée ne peut plus être retirée.
- **Exclusivité** : un article ne peut appartenir qu'à un seul inventaire non clos (Brouillon, En comptage, À valider, Rejeté). Un inventaire général est refusé tant qu'un article est engagé ailleurs ; le message liste les articles concernés et leur inventaire. Les articles sont libérés à la validation ou à l'abandon.

### A.6 Comptage

- **Règle opérationnelle :** saisir la quantité **dès que l'article est compté**, et non plusieurs heures ou jours après un relevé papier.
- À l'enregistrement, le système fige pour la ligne, au même instant :
  - le stock théorique ;
  - le stock opérationnel ;
  - l'écart entre les deux ;
  - le dernier mouvement connu ;
  - la date et l'heure ;
  - l'auteur.

  Ces valeurs ne sont plus jamais recalculées.
- La quantité doit être un entier positif ou nul. Une valeur négative ou non entière est refusée.
- **Un champ vide n'est jamais un zéro** : la ligne reste « non comptée ».
- **Correction** : saisir une autre valeur, ou cocher « Recompter » pour garder la même. C'est un **nouveau comptage**, avec un nouvel instantané ; le journal garde l'ancienne et la nouvelle valeur.
- La saisie n'est possible que pendant la période de comptage. Le contrôleur peut modifier la période avant la soumission ; la modification est journalisée.
- **Motif d'écart obligatoire (C-A)** pour tout écart physique non nul, surplus ou manque :
  - au moins 5 caractères, espaces non compris ;
  - contrôlé par le serveur à la **soumission** et à la **validation** ;
  - signalé dans l'écran de comptage (libellé « Motif obligatoire », champ en rouge) et sur la fiche ;
  - un écart nul n'en demande aucun ;
  - si un recomptage **change la valeur de l'écart**, l'ancien motif est effacé (événement « Motif d'écart effacé », avec l'ancien et le nouvel écart) et doit être ressaisi ; si l'écart ne change pas, le motif est conservé ;
  - chaque motif saisi ou corrigé est journalisé avec son auteur et sa date.
- **Réalignement de projection (C-D)** : sur une ligne comptée qui présente un écart disponible/registre, le contrôleur peut demander, avec un motif d'au moins 10 caractères, qu'à la validation le stock disponible soit **aligné sur le registre**.
  - La demande est **refusée** s'il n'y a aucun écart à corriger.
  - L'opération est distincte de l'ajustement physique, ne crée **aucun mouvement**, est visible du validateur (stock disponible actuel → attendu après validation) et est journalisée séparément.
  - Le validateur accepte ou rejette l'**ensemble** des réalignements de l'inventaire, jamais ligne par ligne.
  - Si l'écart a disparu au moment de la validation, le réalignement n'est pas compté ; l'événement « Réalignement demandé sans effet » le trace.
  - Sans demande, l'écart historique est conservé tel quel.
- L'écran de comptage propose un enregistrement ligne par ligne, ou de toutes les lignes modifiées à la fois.

### A.7 Mouvements pendant l'inventaire

- Les livraisons, réceptions et rebuts continuent normalement.
- L'écart constaté au comptage ne change pas.
- **Aucun mouvement antidaté avant le comptage :** une réception ou un rebut daté d'un jour antérieur au comptage d'un article est refusé, tant que l'inventaire n'est pas abandonné, et même après sa validation. La date du comptage elle-même reste permise.

### A.8 Soumission et validation

- La soumission est possible avec des lignes non comptées, qui sont signalées. Elle est refusée si aucune ligne n'est comptée, ou si un écart non nul n'a pas de motif valable (C-A). Le message liste alors les articles concernés.
- Le validateur dispose d'un **récapitulatif** :
  - nombre d'articles, de comptés, de non comptés ;
  - écarts positifs, négatifs et nuls ;
  - quantités excédentaires et manquantes ;
  - écarts disponible / registre ;
  - régularisations demandées ;
  - écarts sans motif.

  Il dispose aussi de toutes les lignes, avec leur explication et le **contrôle de cohérence actuel**.
- **Contrôles bloquants**, sur l'état actuel du stock. Ils imposent une correction après un rejet : le motif d'écart manquant (C-A), puis :
  1. le registre a changé hors mouvement depuis le comptage (stock initial modifié, par exemple) ;
  2. le stock disponible a été modifié hors mouvement depuis le comptage (par exemple par le paramétrage) ;
  3. le registre deviendrait négatif après ajustement ;
  4. le stock disponible deviendrait négatif après ajustement (ou après la régularisation demandée).
- **Validation tout ou rien**, en une transaction :
  - écart nul : aucun mouvement ;
  - écart positif : mouvement `AJUSTEMENT` de sens « + » ;
  - écart négatif : mouvement `AJUSTEMENT` de sens « − » ;
  - ligne non comptée : aucun mouvement ;
  - chaque mouvement est daté du jour de la validation, lié à l'inventaire (origine `INVENTAIRE`) et à sa ligne ;
  - le stock disponible varie du même écart, ou est aligné si la régularisation a été demandée.
- **Double clic ou double envoi** : la seconde demande constate que l'inventaire est déjà validé et ne crée rien.

### A.9 Inventaire général de reprise

Avant la mise en production des protections de stock (lot H2), un inventaire général sert à établir une situation de référence fiable :
1. créer un inventaire **général** ;
2. compter tous les articles ;
3. pour chaque article où le stock disponible diverge du registre (signalé), demander la **régularisation de projection** avec un motif ;
4. faire valider par un validateur distinct.

Après la validation, pour les articles comptés et régularisés : stock physique = registre = stock disponible. Chaque opération est tracée.

Compléments de la version « finalisation 2026 » utiles à la reprise :

- **Ordre recommandé** : déployer la version et appliquer toutes les migrations (dont H2e, vérifiée par `gestok:verifier-protections-base` = 0) **avant** de lancer l'inventaire de reprise ; aucune réception ni livraison pendant le comptage si possible.
- **Reliquats de commandes** : l'écran de validation signale (bloc « Reliquats de commandes ») les articles inventoriés qui ont encore des quantités attendues sur des commandes validées non closes. Le validateur vérifie qu'aucune livraison physique n'a été rangée sans réception enregistrée ; sinon, la réception est enregistrée par le Gestionnaire avant la validation, ou la commande est soldée par le Validateur commande.
- **État d'inventaire** : PDF et Excel depuis la fiche de l'inventaire (quantités et écarts figés, sans valorisation) ; à archiver avec le procès-verbal de reprise.
- **Notifications** : la soumission est notifiée aux seuls validateurs d'inventaire qui n'ont pas participé ; la validation et le rejet sont notifiés au créateur et à l'auteur de la soumission.
- **Continuité** : `gestok:continuite` (ou la page « Continuité ») signale un inventaire sans validateur distinct des participants ; attribuer le rôle `ValidateurInventaire` à une autre personne avant la soumission.
- **Tableaux de bord** : le Contrôleur de stock et le Validateur d'inventaire disposent chacun d’un espace dédié : inventaires ouverts par statut et derniers validés (contrôleur) ; inventaires à examiner, ceux non décidables pour cause de participation, et validés du mois (validateur).

---

## Partie B : guide technique

### B.1 Données (migrations, non exécutées sur une base réelle)

| Migration | Contenu |
|---|---|
| `2026_12_17_000001_creer_le_module_inventaire` | Tables `inventaires`, `inventaire_lignes`, `historique_inventaires`. Index unique `inventaire_lignes.article_engage` pour l'exclusivité ; unicité de `(inventaire_id, article_id)` ; `ON DELETE RESTRICT` vers les articles et les inventaires |
| `2026_12_17_000002_ajouter_le_sens_et_la_ligne_d_inventaire_aux_mouvements` | Sur `mouvement_stocks` : `sens` (`+`/`-`, NULL hors ajustements d'inventaire) ; `inventaire_ligne_id` **unique** ; index `(article_id, date_mouvement, id)`. Retour arrière compatible MySQL et MariaDB |
| `2026_12_17_000003_creer_les_roles_de_l_inventaire` | Rôles et permissions, idempotente, sans attribution |

Toutes les migrations sont additives : aucune donnée existante n'est modifiée, et les anciens `AJUSTEMENT` sans sens restent ignorés.

### B.2 Composants

| Composant | Rôle |
|---|---|
| `App\Models\Inventaire`, `InventaireLigne`, `HistoriqueInventaire` | Modèles. Gardes : inventaire validé ou abandonné non modifiable ; aucune suppression d'inventaire ; ligne ajustée non modifiable ; suppression permise seulement pour une ligne non comptée d'un inventaire ouvert ; journal en ajout seul |
| `App\Inventaires\GestionInventaires` | **Seul point d'écriture** : création, en-tête, sélection, démarrage, saisie, soumission, rejet, reprise, abandon, validation |
| `App\Inventaires\AnalyseInventaire` | Récapitulatif, motifs manquants (C-A), contrôles de cohérence et effet du réalignement (C-D), partagés par les écrans et la validation |
| `App\Inventaires\LectureStock` | Lecture du registre et de la projection ; variation depuis un mouvement de référence |
| `App\Inventaires\PlancherComptage` | Refus des dates antérieures au comptage (réception, rebut) |
| `App\Inventaires\Perimetre` | Périmètres (C-C : inventaires non clos ouverts à tout ControleurStock), non-auto-validation, intervenants |
| `App\Inventaires\JournalInventaires` | Journal, écrit obligatoirement dans la transaction de l'opération |
| `App\Inventaires\NumerotationInventaires` | Référence `INV-AAAA-NNNN`, atomique (`compteurs_numeros`) |
| `App\Policies\InventairePolicy` | `viewAny`, `view`, `create`, `piloter`, `decider` |
| `App\Http\Controllers\InventaireController` + `App\Http\Requests\Inventaires\*` | Écrans et actions, sans calcul ni écriture directe |
| Capacités (`App\Autorisation\Capacites`) | `controler-inventaires` et `decider-inventaires` (rôle ET permission), `consulter-inventaires-valides` (Gestionnaire, Consultant). Leurs noms diffèrent volontairement des permissions : Spatie accorde automatiquement une ability portant le nom d'une permission détenue |

### B.3 Transactions, verrous, idempotence

- Ordre de verrouillage : inventaire → lignes → articles **par identifiant croissant**. La livraison et désormais la réception suivent le même ordre.
- Instantané de comptage : pris sous verrou de l'article. La livraison, la réception, le rebut (désormais transactionnel) et la validation verrouillent aussi l'article.
- La validation contrôle toutes les lignes avant toute écriture. Une erreur annule toute la transaction (3 tentatives en cas d'interblocage).
- Projection : mise à jour conditionnelle (`WHERE stock_disponible = valeur lue`).
- Idempotence : verrou de l'inventaire et statut, plus l'unicité de `mouvement_stocks.inventaire_ligne_id`.

### B.4 Valorisation (CMUP)

Les règles historiques sont inchangées. Seul ajout, l'ajustement signé :
- **manque (−)** : traité comme une sortie ; le CMUP ne change pas ; la valeur est le CMUP applicable ;
- **surplus (+)** : le stock augmente au **CMUP courant, qui ne change pas**. Si le CMUP n'est pas déterminable, il le reste. Sur un stock sans aucun coût connu, il devient non déterminable (cause `ajustement_sans_cout`). Aucun coût n'est inventé.

**Dans les états (C-B, option A)**, les ajustements sont présentés **à part** :
- **état en quantité** : colonnes « Ajustements + (Surplus) » et « Ajustements − (Manques) » ;
- **état valorisé** : les mêmes colonnes, en quantité et en valeur ;
- **états des entrées et des sorties** : réceptions d'une part, livraisons et rebuts d'autre part, **sans** ajustement ;
- **nouvel état « Ajustements d'inventaire »** (PDF et Excel, menu « Etat des Stocks ») : date, référence de l'inventaire, article, sens, quantités (surplus / manque), CMUP appliqué, valeurs (surplus / manque), motif de l'écart ; totaux des surplus et des manques séparés, par catégorie et au total général ;
- équation : stock de début + entrées + surplus − sorties − manques = stock de fin ;
- les périodes sans ajustement donnent des résultats identiques, hormis les nouvelles colonnes à zéro ;
- les anciens `AJUSTEMENT` sans sens restent ignorés et signalés ;
- le calcul du CMUP n'est pas modifié.

### B.5 Modifications de mécanismes existants

| Mécanisme | Modification | Justification |
|---|---|---|
| Mise au rebut (`ArticleController::miseRebut`) | Transaction, verrou de l'article, décrément conditionnel, refus d'une date antérieure au comptage. Messages et mouvement inchangés | E-01 (rapport H1) ; nécessaire à un instantané fiable ; règle demandée |
| Réception (`CommandeController::livrer`) | Articles verrouillés par identifiant croissant ; refus d'une date antérieure au comptage | Évite les interblocages avec la validation ; règle demandée |
| `MouvementStock` | Champs `sens` et `inventaire_ligne_id` ; `sens` réservé aux ajustements | Ajustements signés |
| `OrigineMouvement::INVENTAIRE` | Pointe sur `Inventaire` (`source_id` = inventaire) | Traçabilité |
| Seeder | Le SuperAdmin ne reçoit pas les permissions d'inventaire | Attribution explicite |
| Menu, liste des mouvements, tableau de bord Consultant | Entrée « Inventaires » ; libellés « Ajustement + » et « Ajustement − » | Interface |

### B.5 bis Fuseau horaire (I-07)

Le fuseau de l'application est **`Africa/Ouagadougou`** (`config/app.php`), soit UTC+00:00 toute l'année, sans heure d'été. Le passage depuis `UTC` ne décale aucune date ni aucun horodatage existant.

Il s'applique à toutes les dates du module : début et fin des périodes, date et heure des comptages, plancher des mouvements, date des ajustements (jour de la validation), affichage dans les écrans, les historiques et les états. Un test dédié le vérifie.

### B.6 Tests

`tests/Feature/Inventaire/` : 81 tests, 725 assertions, répartis en neuf fichiers :
- création ;
- comptage ;
- circuit ;
- validation ;
- sécurité ;
- non-régression ;
- corrections finales (C-A, C-C, C-D, DM-4) ;
- états des ajustements (C-B) ;
- fuseau horaire.

La suite complète a aussi été exécutée sur la base de test isolée `gestok_test`. Les résultats figurent dans `docs/RAPPORT_IMPLEMENTATION_INVENTAIRE.md` et dans `docs/RAPPORT_CORRECTIONS_FINALES_INVENTAIRE.md`.

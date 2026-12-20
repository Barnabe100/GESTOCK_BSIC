# GESTOCK — Refonte globale des formulaires de création et de modification

Branche : `feature/gestok-finalisation-globale-dec2026` — base `053a688513e0d1697f0b1b85b55037870b49a833`.
Modifications laissées dans l'environnement de travail, **non committées**.

## 1. Formulaires traités

| Module | Création | Modification |
|---|---|---|
| Demandes | `demandes/create` | `demandes/edit` |
| Commandes | `commandes/create` | `commandes/edit` |
| Utilisateurs | `users/create` | `users/edit` (y compris « Modifier mon profil ») |
| Articles | `articles/create` | `articles/edit` |
| Catégories | `categories/create` | `categories/edit` |
| Types d'articles | `type_articles/create` | `type_articles/edit` |
| Fournisseurs | `fournisseurs/create` | `fournisseurs/edit` |
| Agences | `agences/create` | `agences/edit` |
| Départements | `departements/create` | `departements/edit` |
| Services | `services/create` | `services/edit` |
| Inventaires | `inventaires/create` | `inventaires/edit` |
| Autres formulaires trouvés | `jours-feries/create`, `jours-feries/edit` (et le formulaire de désactivation) ; `profile/profil` (Mon profil) et `profile/edit` (Mon compte), harmonisés légèrement | |

Non traités : `articles/Others/create|edit` — ces vues ne sont reliées à aucune route ni à aucun contrôleur (code mort). Elles ne sont pas affichables, donc laissées en l'état.

## 2. Améliorations apportées

### Demandes : une seule page
Les trois sections s'enchaînent sur la même page, en création comme en modification.

- **A. Informations générales**
  - La date est imposée par le système et n'est pas modifiable. Le champ n'est plus transmis ; le serveur l'ignorait déjà.
  - Objet obligatoire (255 caractères maximum).
  - Description facultative (5 000 caractères maximum).
- **B. Articles demandés**
  - Choix de l'article dans le catalogue, avec recherche (Select2, recherche insensible aux accents), et saisie de la quantité.
  - Plusieurs lignes possibles. Une ligne peut être retirée avant l'enregistrement.
  - Un doublon est signalé sous la ligne, et l'envoi est bloqué tant qu'il n'est pas corrigé.
- **C. Récapitulatif**
  - Nombre d'articles, quantité totale et liste des lignes.
  - Statut après enregistrement.
  - Rappel que la soumission reste une étape distincte.
- **Enregistrement**
  - L'en-tête, toutes les lignes et l'événement de journal « création » sont écrits dans **une seule transaction**.
  - Le statut reste « En préparation ».
  - Aucun mouvement de stock n'est créé.
  - Les quantités accordées ne sont jamais écrites.
  - L'avertissement de stock insuffisant est conservé : il n'est pas bloquant, ne montre jamais la valeur du stock et cite les articles concernés.
  - Avec au moins un article, la page suivante est le détail de la demande, d'où elle se soumet. Sans article, le comportement précédent est inchangé : retour à « Mes demandes » avec le message d'accompagnement.
- **Modification**
  - Même présentation.
  - Accès inchangé : le propriétaire seulement, avant la validation du supérieur. Hors de ces conditions, l'accès est refusé (403) et les lignes sont donc figées.
  - L'en-tête et les lignes sont mis à jour dans une transaction, sur la demande verrouillée. Les conditions sont revérifiées sous verrou.
  - Une ligne conservée est mise à jour sur place : sa quantité accordée n'est jamais remise à zéro.
  - Après la soumission, chaque ajout, modification ou retrait est journalisé, selon la règle existante (`MODIFICATION_LIGNES`).

### Commandes : une seule page
- **A. Informations générales**
  - Fournisseur, date, n° du bon de commande, n° de facture proforma, libellé.
  - **Montant global (plafond)**, saisi par l'utilisateur, avec une aide explicite.
- **B. Lignes**
  - Article, quantité et prix unitaire. Le prix est **pré-rempli depuis le prix de l'article et reste modifiable**.
  - Le montant de chaque ligne est calculé à l'écran.
  - Ajout et retrait de lignes.
- **C. Récapitulatif**
  - Nombre de lignes, quantité totale et total des lignes.
  - Rappel du montant global saisi et reste à répartir.
  - Alerte en cas de dépassement.
- **Montant global**
  - Il n'est **jamais calculé à partir des lignes**.
  - Le total des lignes ne peut pas dépasser le plafond : la règle existante des lignes est appliquée à l'ensemble saisi, côté serveur et à l'écran.
- **Enregistrement**
  - Une seule transaction.
  - Statut « En préparation ».
  - Aucun mouvement de stock.
- **Inchangés**
  - Validation par le ValidateurCommande.
  - Réception par le Gestionnaire, par le registre des stocks.
  - Clôture, droits et historique.
- **Modification**
  - Même présentation.
  - Possible seulement « En préparation » et sans validation. La condition est revérifiée sous verrou.
  - L'en-tête et les lignes sont enregistrés en une transaction. En cas de dépassement du plafond, rien n'est enregistré, l'en-tête compris.

### Autres formulaires
Tous les autres formulaires suivent la même présentation :

- titre explicite et sections homogènes ;
- libellés reliés aux champs (`for`/`id`) ;
- même marque pour les champs obligatoires, avec le rappel « Les champs marqués d'un * sont obligatoires » ;
- aide contextuelle ;
- erreur affichée **sous chaque champ** et récapitulatif des erreurs en tête ;
- boutons homogènes : action principale verte, puis Retour en gris ;
- une seule colonne sur mobile ;
- protection contre le double envoi.

## 3. Anomalies de l'audit corrigées
1. Aucune erreur n'était affichée sur les formulaires des demandes, commandes, agences, services et inventaires. Les erreurs s'affichent maintenant sous les champs, avec un récapitulatif.
2. Le n° de bon de commande déjà utilisé en modification provoquait une erreur technique 1062. Il donne maintenant un message clair : « Ce numéro de bon de commande est déjà utilisé par une autre commande. » La règle d'unicité est inchangée. Une saisie simultanée est aussi interceptée.
3. Le montant de la commande n'était pas contrôlé comme un nombre. Il l'est maintenant (nombre, positif ou nul) en création et en modification.
4. Les valeurs saisies sont conservées après un échec de validation, y compris les lignes dynamiques, avec leurs clés et leurs erreurs ligne par ligne.
5. Les libellés n'étaient pas reliés à leurs champs, les marques d'obligation manquaient en modification, et les formulaires n'avaient ni sections ni récapitulatif. Tout cela est corrigé.
6. Les lignes des demandes et des commandes devaient être ajoutées une par une depuis le détail. Elles se saisissent maintenant sur la page de création ou de modification. Les formulaires du détail sont conservés.
7. Messages en français. Contrôles client et serveur alignés : voir le point 10 pour les écarts conservés volontairement.

## 4. Nouvelles anomalies trouvées et corrigées
1. **Agences** : un code déjà utilisé, en création ou en modification, provoquait une erreur technique (index unique en base, sans contrôle de validation). Message ajouté : « Ce code est déjà utilisé par une autre entité. »
2. **Agences** : un nom vide en modification provoquait une erreur technique (la colonne est non nulle). Le nom est maintenant contrôlé comme à la création, avec le message « Le nom est obligatoire. »
3. **Départements** : un code déjà utilisé en modification provoquait une erreur technique (unicité sans exclusion de la fiche elle-même). Corrigé avec un message clair.
4. **Fournisseurs** : une adresse e-mail invalide était acceptée côté serveur. Elle est maintenant contrôlée, et le champ reste facultatif.
5. **Longueurs et capacités** : un texte de plus de 255 caractères, une quantité ou un montant au-delà de la capacité des colonnes provoquait une erreur technique. Ce sont maintenant des messages clairs.
6. **Pendant la vérification visuelle** : le message de doublon d'une ligne était calculé mais restait masqué (classe `invalid-feedback` de Bootstrap). Corrigé et revérifié.
7. **Commande en modification** : le fournisseur actuel, s'il a été archivé depuis, n'était plus proposé. Il reste maintenant présélectionné.

## 5. Fichiers

**Créés**
- `app/Formulaires/LignesSaisies.php` : lecture des lignes saisies, lignes vides ignorées, clés conservées.
- `app/Demandes/LignesDemande.php` : règles, contrôles, création et alignement des lignes, journal.
- `app/Commandes/LignesCommande.php` : règles, contrôles, plafond, création et alignement des lignes.
- `public/assets/css/gestok-formulaires.css`
- `public/assets/js/gestok-formulaires.js`
- `resources/views/components/formulaire/{carte,section,champ,erreurs,mention-requis}.blade.php`
- Partiels `formulaire.blade.php` des demandes, commandes, agences, services, départements, catégories, fournisseurs, types d'articles et articles.
- `resources/views/{demandes,commandes}/partials/ligne-formulaire.blade.php`
- `tests/Feature/Finalisation2026/J1RefonteFormulairesTest.php` (23 tests).
- `docs/RAPPORT_REFONTE_FORMULAIRES_2026.md`

**Modifiés**
- Contrôleurs `Demande`, `ArticleDemande`, `Commande`, `Agence`, `Departement` et `Fournisseur`. Pour `ArticleDemande`, seule la journalisation est déléguée au service commun ; elle est identique.
- Vues create/edit des modules du point 1.
- `inventaires/partials/erreurs`, `articles/partials/champ_code`, `profile/edit`, `profile/profil`.
- `partials/public/styles|scripts` : chargement unique du CSS et du JS communs.
- Tests `LotGFormulairesTest` et `G4ListesDeSelectionTest` : assertions de balisage adaptées à la nouvelle présentation, avec les mêmes intentions vérifiées.

**Supprimés** : aucun.

## 6. Choix techniques et composants communs
- **Composants Blade**
  - `x-formulaire.carte`, `x-formulaire.section`, `x-formulaire.champ` (libellé, marque, aide et erreur sous le champ) ;
  - `x-formulaire.erreurs` (récapitulatif) et `x-formulaire.mention-requis` ;
  - `x-actions-formulaire`, déjà existant, est réutilisé.
- **Script unique `gestok-formulaires.js`** (jQuery et Select2 déjà présents, aucune nouvelle dépendance) :
  - lignes dynamiques : ajout, retrait, prix pré-rempli, montant de ligne, doublons, récapitulatif et plafond ;
  - accessibilité des erreurs ;
  - envoi unique.
  - Il est chargé une seule fois par le gabarit.
- **Compatibilité**
  - En modification, les lignes ne sont traitées que si le formulaire envoie le marqueur `avec_lignes`. Une requête sans marqueur ne touche que l'en-tête, comme avant.
  - Les routes ligne par ligne existantes du détail sont inchangées.
- **Alignement des lignes en modification** : l'appariement se fait par article. Une ligne conservée est mise à jour sur place, un nouvel article crée une ligne, un article retiré supprime sa ligne. Les autres données d'une ligne, comme la quantité accordée, sont ainsi préservées.

## 7. Résultats MariaDB et MySQL 8
Campagnes complètes exécutées sur l'état final, avec les configurations existantes qui excluent H4 :
- **MariaDB 10.11** (`gestok_test`) : **OK — 1441 tests, 12 390 assertions**, 0 échec.
- **MySQL 8.0.33** (`gestok_h2a_test`, serveur jetable sur le port 3308) : **OK — 1441 tests, 12 390 assertions**, 0 échec.

Les 1441 tests comprennent les 23 nouveaux tests `J1RefonteFormulairesTest`. Une passe intermédiaire sur MariaDB avait révélé 2 échecs (G4 : balisage exact des listes) ; ils ont été corrigés avant la campagne finale.

## 8. Résultats visuels et responsive
Les pages ont été vérifiées dans Chromium (Playwright), sur une base jetable `gestok_visuel` avec des données fictives, en trois tailles : ordinateur 1366×800, tablette 820×1180 et mobile 390×844.

- **Pages vérifiées** : 19.
  - Demandes et commandes en création et en modification.
  - Création des utilisateurs, articles, agences, services, départements, fournisseurs, catégories, types d'articles et jours fériés.
  - Création d'inventaire.
  - Modification des utilisateurs, articles et agences.
  - Mon profil et Mon compte.
- **Mise en page** : aucun débordement horizontal ; une seule colonne sur mobile.
- **Erreurs JavaScript** : aucune.
  - Seules erreurs de console : 404 sur `fa-solid-900.woff2/.ttf`. Ces fichiers de police sont absents du dépôt depuis l'origine ; les icônes s'affichent par le script SVG. Voir le point 9.
- **Scénarios vérifiés**
  - Ajout, retrait et doublon de ligne (doublon affiché, envoi bloqué).
  - Récapitulatif et prix pré-rempli puis modifié.
  - Montant de ligne, rappel du plafond, reste à répartir, alerte et blocage en cas de dépassement.
  - Erreurs serveur sous les champs, avec les lignes conservées.
  - Enregistrement réussi (demande et commande).
  - Doublon de n° de bon en modification (message propre).
  - Erreur de dates d'inventaire.

## 9. Anomalies restantes
- Fichiers de police Font Awesome `fa-solid-900.woff2/.ttf` absents du dépôt (anomalie antérieure, 404 en console, sans effet visible). Non corrigé : ce sont des fichiers binaires à fournir.
- Les vues `articles/Others/*` ne sont reliées à aucune route : à supprimer lors d'un nettoyage.
- Les modifications de lignes de commande ne sont pas journalisées, ni en préparation ni ailleurs. C'est le comportement existant, conservé.
- Les modifications d'en-tête d'une demande soumise ne sont pas journalisées (règle existante : seules les lignes le sont). Voir le point 10.

## 10. Points nécessitant une décision métier
1. **Création de commande** : libellé, n° de facture proforma et montant global sont obligatoires à l'écran (comportement existant, attribut `required`) mais facultatifs côté serveur ; ils sont obligatoires en modification. Le serveur n'a pas été durci, faute d'arbitrage. Faut-il les rendre obligatoires côté serveur à la création ?
2. **Rattachement d'un utilisateur à une agence** : l'astérisque était affiché sans aucun contrôle, ni à l'écran ni côté serveur. La marque a été retirée et une aide explique la conséquence. Faut-il rendre l'agence obligatoire ?
3. **Articles des lignes de commande** : le serveur accepte tout article existant (règle existante), alors que l'écran propose les articles actifs ayant un prix. Faut-il refuser côté serveur les articles archivés ou sans prix ?
4. **Journalisation de l'en-tête d'une demande déjà soumise** (objet, description) : faut-il la tracer, comme les lignes ?
5. **Lignes de demande à la création** : elles restent facultatives, comme avant. Faut-il exiger au moins une ligne dès l'enregistrement ? La soumission l'exige déjà.

## 11. à 13. Confirmations
- Aucune connexion à la base réelle `ges_stock`, aucune migration ni donnée de production touchée. Les tests ont tourné sur `gestok_test` (MariaDB 10.11) et `gestok_h2a_test` (MySQL 8 jetable). La base visuelle `gestok_visuel` était jetable et a été supprimée après usage.
- Aucun commit, aucun push, aucun merge, aucune PR ni aucun déploiement.
- `tests/Feature/Etats/H4ClotureEtatsAjustementsTest.php` : empreinte `cce89058…6314ed` vérifiée avant et après ; le fichier reste non suivi et absent de tout commit.

---

## Annexe — Arbitrages métier appliqués après la refonte

Les décisions ci-dessous remplacent les 5 points du § 10.

1. **Champs obligatoires des commandes.**
   - À la création, le libellé, la facture proforma et le montant global sont désormais obligatoires côté serveur, comme à l'écran et en modification.
   - Le montant global reste l'enveloppe plafond saisie : il n'est jamais calculé à partir des lignes.
2. **Rattachement des utilisateurs.**
   - L'agence est obligatoire, à la création comme en modification, dans le formulaire comme dans l'import (règle commune `RattachementCompte`).
   - La cohérence est vérifiée : le département doit appartenir à l'agence, et le service au département. L'import la contrôle désormais aussi, en tout ou rien.
   - Les exceptions existantes sont conservées : comptes d'installation et comptes techniques déclarés (`ClassementComptes::horsRattachement`).
   - En modification, le contrôle a lieu après la vérification des droits : un refus de droits reste un refus 403.
   - Un compte ancien sans agence doit recevoir une agence lors de sa prochaine modification.
3. **Articles des commandes.**
   - Un article archivé est refusé dans une nouvelle ligne, sur la page unique comme dans l'ajout ligne par ligne du détail. Une ligne existante dont l'article a été archivé depuis reste modifiable.
   - Un article actif sans prix enregistré est proposé ; son prix unitaire doit alors être saisi (nombre, positif ou nul, règle existante). Sans prix valide, la ligne est refusée.
   - Le prix reste modifiable. Les calculs et la règle du plafond sont inchangés.
4. **Demandes soumises.**
   - Une modification de l'objet ou de la description après la soumission crée un événement `modification_entete`, enregistré dans la même transaction.
   - L'événement contient l'auteur (identifiant et nom), la date et l'heure, puis, pour chaque champ modifié, son nom, l'ancienne et la nouvelle valeur.
   - Il est visible dans l'historique de la demande. En préparation, rien n'est journalisé.
   - Droits, circuit et règles des lignes sont inchangés.
5. **Demandes sans article.**
   - Fonctionnement conservé : une demande peut être enregistrée sans article, et la soumission exige au moins un article (règle existante, désormais couverte par un test).

Tests : `tests/Feature/Finalisation2026/J2ArbitragesMetierTest.php` (13 tests). Dix fichiers de tests existants ont été adaptés, sans changer ce qu’ils vérifient : huit pour fournir une agence (comptes) et deux pour fournir libellé, proforma et montant (commandes).

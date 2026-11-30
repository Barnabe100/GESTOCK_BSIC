# GESTOK : dossier de validation des tableaux de bord (version 4)

**Date :** 30/11/2026

**Branche :** `feature/evolution-module-demandes` (HEAD `4631bd5`). Ce dossier et les maquettes modifiées ne sont **pas commités**.

**Nature :** documentation seulement.
- **Aucune implémentation** : aucun code applicatif, aucune route, permission, capacité, politique, migration, donnée, aucun contrôleur, modèle, service ni vue de l'application modifiés.
- Les maquettes sont isolées, sans données réelles. **Tous les chiffres sont fictifs.**

**Historique du dossier :**

| Version | Contenu |
|---|---|
| 1 | Présentation |
| 2 | Décisions sur les tableaux de bord Demandeur, Supérieur, Gestionnaire et Consultant |
| 3 | Arbitrages sur l'administration, les valideurs et les questions Q1 à Q7 |
| 4 (ce document) | Arbitrages définitifs des sept derniers points : C-Q1, A-P1, D-P1, F-P1, Q1-P1, Q4-P1, P-ADM ; complément Q4 : alerte de retard également sur le tableau de bord du Gestionnaire |
| Phase 2 | Implémentation des huit tableaux de bord : `docs/RAPPORT_TABLEAUX_DE_BORD_PHASE2.md` |

**Légende :**

| Étiquette | Sens |
|---|---|
| **[VALIDÉ]** | Décision validée par vos soins, reprise fidèlement |
| **[PROPOSITION]** | Proposition de Claude, non validée |
| **[À ARBITRER]** | Question encore ouverte |

**Dans cette version 4, toutes les décisions sont [VALIDÉ].** Il ne reste aucune proposition ni aucune question ouverte (§ 13).

---

## 1. Tableau récapitulatif

| Réf. | Sujet | Statut | § |
|---|---|---|---|
| A1 à A7 | Demandeur | **[VALIDÉ]** | 3 |
| A-P1 | Zone « collègues » limitée à trois champs ; « Dernières activités » conservée | **[VALIDÉ]** (version 4) | 3 |
| B1 à B8 | Supérieur | **[VALIDÉ]** | 4 |
| B-P1 | Événements de départ du délai | **[VALIDÉ]** (Q4) | 4 et 12 |
| C1 à C9 | Gestionnaire | **[VALIDÉ]** | 5 |
| C-Q1 | Montant dans une zone financière distincte ; six indicateurs, pas de septième carte | **[VALIDÉ]** (version 4) | 5 |
| D1 à D9 | Consultant | **[VALIDÉ]** | 6 |
| D-P1 | Indicateurs de flux selon la période des filtres ; articles critiques à l'état actuel | **[VALIDÉ]** (version 4) | 6 |
| E1 à E8 | Admin | **[VALIDÉ]** | 7 |
| F1 à F9 | SuperAdmin | **[VALIDÉ]** | 8 |
| F-P1 | Demandes clôturées sur l'année civile en cours ; tendances sur 12 mois glissants | **[VALIDÉ]** (version 4) | 8 |
| G1 à G6 | ValidateurDemande | **[VALIDÉ]** | 9 |
| H1 à H7 | ValidateurCommande | **[VALIDÉ]** | 10 |
| Q1 | Multirôle : approche hybride et ordre de priorité | **[VALIDÉ]** | 11 |
| Q1-P1 | Onglet métier affiché seulement si le rôle **et** les capacités sont détenus | **[VALIDÉ]** (version 4) | 11 |
| Q2 | Comptes actifs | **[VALIDÉ]** | 12 |
| Q3 | Articles à paramétrer | **[VALIDÉ]** | 12 |
| Q4 | Délais : alertes de 3 jours ouvrés sur les tableaux de bord Supérieur, Gestionnaire et ValidateurDemande | **[VALIDÉ]** (complété en version 4) | 4, 5, 9 et 12 |
| Q4-P1 | Seuils dans un fichier de configuration, un par étape, sans écran de réglage | **[VALIDÉ]** (version 4) | 12 |
| Q5 | Montants | **[VALIDÉ]** | 12 |
| Q6 | Retrait du tableau global | **[VALIDÉ]** (appliqué lors de l'implémentation, phase 2) | 12 |
| Q7 | Périodes | **[VALIDÉ]** | 12 |
| P-ADM | Alerte des remplacements officiels en vigueur expirant dans les 7 jours | **[VALIDÉ]** (version 4) | 7 et 8 |

---

## 2. Règles de sécurité et périmètres existants (inchangés)

Ils s'appliquent à **tous** les tableaux de bord :
- les données sont calculées **côté serveur, par profil** ; une donnée non autorisée n'est **ni calculée ni transmise** au navigateur (règle E10 étendue) ;
- **masquer un bouton ne protège rien :** chaque action reste contrôlée par les politiques et les capacités existantes, à chaque requête ;
- **aucun onglet ne confère de permission** ; l'ordre de priorité ne modifie jamais les droits (Q1) ;
- **aucune auto-validation** ni auto-rejet (`DemandePolicy::deciderSuperieur`, `deciderGestionnaire`, `deciderFinale`). Pour les commandes, la personne qui a soumis ne valide pas (règle 3.6) ;
- les liens utilisent l'**ULID**, les références affichées le **numéro métier** (`DEM-AAAA-NNNNNN`, numéro de bon de commande) ;
- les **archives** sont exclues des indicateurs.

| Rôle | Périmètre de données | Jamais transmis |
|---|---|---|
| Demandeur | Ses demandes ; demandes de collègues **à réceptionner** (règle de réception existante), réduites à trois champs | Stock, montants, données globales, contenu des demandes de collègues |
| Supérieur | Entités de son habilitation et remplacements officiels en vigueur (N03, Q3) ; ses propres demandes non décidables | Montants, nombre d'utilisateurs, stocks |
| Gestionnaire | Circuit des demandes, commandes, stocks (droits existants) | Administration des comptes, nombre d'utilisateurs |
| Consultant | Stocks et mouvements de l'organisation ; demandes de son entité (N01) | Montants, nombre d'utilisateurs, actions |
| Admin | Comptes, remplacements, organisation | Demandes, commandes, états, montants, protections en base |
| SuperAdmin | Tout, selon ses capacités | — (supervision seulement, aucune action opérationnelle sur le tableau de bord) |
| ValidateurDemande | Toutes les demandes (`consulter-toutes-demandes`) | Montants, stocks, nombre d'utilisateurs |
| ValidateurCommande | Commandes (`voir-commandes`) | Stocks, nombre d'utilisateurs, demandes d'autrui ; **pas de réception** |

---

## 3. Demandeur

**Fichiers :** `docs/maquettes-tableaux-de-bord/1-demandeur.html` et `captures/1-demandeur.png`.

| Réf. | **[VALIDÉ]** |
|---|---|
| A1 | Réceptions des **collègues** dans une **zone séparée** |
| A2 | **Bandeau** des rejets actifs à corriger |
| A3 | Barre d'avancement en **cinq étapes** |
| A4 | Demandes clôturées sur l'**année civile en cours** |
| A5 | Confirmation de réception : **formulaire existant**, commentaire obligatoire |
| A6 | Données personnelles limitées à **ses demandes** |
| A7 | **Aucun** stock, montant ni donnée globale transmis |

**[VALIDÉ] A-P1 (version 4) :**
- la zone « Réceptions à confirmer pour vos collègues » affiche **uniquement** le numéro de la demande, le nom du collègue et la date de livraison ;
- aucune autre donnée de la demande d'un collègue n'est transmise au-delà de ce qui est nécessaire à la réception autorisée (ni objet, ni lignes, ni quantités) ;
- la zone « Dernières activités » est **conservée**, limitée au journal des **demandes personnelles** du Demandeur.

**Multirôle :** la maquette représente un compte qui n'a que le rôle Demandeur ; il n'a donc aucun onglet.

## 4. Supérieur

**Fichiers :** `2-superieur.html` et `captures/2-superieur.png`.

| Réf. | **[VALIDÉ]** |
|---|---|
| B1 | Alerte orange après **3 jours ouvrés** (lundi à vendredi hors jours fériés configurés, seuil configurable par étape, Q4-P1) |
| B2 | Quatre indicateurs : en attente ; rejets à corriger à son niveau ; validées dans le mois ; délai moyen |
| B3 | Délai moyen sur données fiables seulement : **journal depuis le 29/11/2026** |
| B4 | Décision **sur la fiche**, jamais depuis le tableau de bord |
| B5 | Périmètre strict : habilitations, remplacements officiels **en vigueur**, ses demandes exclues |
| B6 | Circuit en **six cases interactives**, limité au périmètre |
| B7 | « Vos dernières décisions » : référence et objet, date, type, motif |
| B8 | Vérifications serveur et interdiction de l'auto-validation |
| B-P1 | Délai compté depuis la dernière `soumission` ou `nouvelle_soumission` (validé par Q4) |

**Multirôle :** onglets et synthèse « Mes demandes » (Q1, Q1-P1).

## 5. Gestionnaire

**Fichiers :** `3-gestionnaire.html` et `captures/3-gestionnaire.png`.

| Réf. | **[VALIDÉ]** |
|---|---|
| C1 | Deux files distinctes : **demandes** et **commandes** |
| C2 | **Six indicateurs :** quantités à attribuer ; demandes à livrer (dont bloquées) ; réceptions en attente ; commandes en préparation (dont prêtes) ; commandes à réceptionner ; articles critiques (dont ruptures) |
| C3 | Priorité : bloqué, puis ancienneté, puis normal |
| C4 | Livraison **intégrale** |
| C5 | Entrées et sorties sur **6 mois glissants**, deux séries, valeurs et mois visibles |
| C6 | Alertes de stock : article, disponible, seuil, accordé non livré |
| C7 | Activité récente : date, référence, auteur (journal existant) |
| C8 | Colonne « **Origine** » |
| C9 | Montant (voir Q5 et C-Q1) |
| Q3 | Articles critiques **hors articles jamais paramétrés** ; compteur distinct **« Articles à paramétrer »** (affiché sous les alertes de stock) |
| Q4 | **Alerte de retard** sur les demandes « En attente gestionnaire » depuis plus de **3 jours ouvrés**, comptés depuis `validation_superieur` (seuil propre à l'étape, configurable) |
| Q4 | **Pas de seuil de délai pour la file des commandes** : classement par ancienneté seulement |

**[VALIDÉ] C-Q1 (version 4) :**
- exactement **six indicateurs opérationnels** ;
- le montant annuel validé et sa part déjà livrée sont affichés dans une **zone financière distincte** ;
- **aucune septième carte**.

## 6. Consultant

**Fichiers :** `4-consultant.html` et `captures/4-consultant.png`.

| Réf. | **[VALIDÉ]** |
|---|---|
| D1 | Cinq indicateurs : entrées, sorties, articles en stock critique, **nombre** de commandes réceptionnées, demandes clôturées de son entité |
| D2 | Sorties = `SORTIE` + `REBUT` |
| D3 | Stocks et mouvements : **organisation** ; demandes et top articles : **son entité** (N01) |
| D4 | **Courbes**, deux séries, **12 mois glissants**, valeurs et mois visibles |
| D5 | Filtres : date de début, date de fin, catégorie, article ; période initiale de 12 mois glissants |
| D6 | Derniers mouvements : date, type, article, quantité, origine lisible |
| D7 | Top articles : nom, quantité totale, **nombre de demandes**, tri décroissant |
| D8 | Lecture seule |
| D9 | Montants et nombre d'utilisateurs ni calculés ni transmis |
| Q3 | Stock critique hors articles jamais paramétrés (pas de compteur « à paramétrer » pour le Consultant) |

**[VALIDÉ] D-P1 (version 4) :**

| Indicateur | Période | Périmètre |
|---|---|---|
| Entrées | Période choisie dans les filtres | Organisation |
| Sorties | Période choisie dans les filtres | Organisation |
| Commandes réceptionnées | Période choisie dans les filtres | Organisation (nombre seulement) |
| Demandes clôturées | Période choisie dans les filtres | Agence ou département du Consultant (N01) |
| Articles critiques | **État actuel du stock**, indépendant de la période | Organisation |

Les articles les plus demandés restent limités à l'agence ou au département du Consultant (N01).

## 7. Admin

**Fichiers :** `5a-admin.html` et `captures/5a-admin.png`.

| Réf. | **[VALIDÉ]** |
|---|---|
| E1 | Expérience **distincte** de celle du SuperAdmin, adaptée à ses capacités (comptes, remplacements, agences, départements, services) |
| E2 | **Aucune synthèse** des demandes, commandes, états ou montants, **même non cliquable** |
| E3 | État des protections en base **réservé au SuperAdmin** |
| E4 | **Pas d'historique des blocages** dans cette phase |
| E5 | Diagnostics « entités sans supérieur » et « comptes sans rôle » **reportés** |
| E6 | Comptes actifs = **non désactivés et non bloqués** ; bloqués et désactivés affichés **séparément** |
| E7 | **Pas de graphique** sans besoin fonctionnel confirmé |
| E8 | Raccourcis limités aux fonctions accessibles à l'Admin |

**Contenu de la maquette :**
- indicateurs : comptes actifs, comptes bloqués, comptes désactivés (trois cartes séparées), remplacements en vigueur, structure ;
- dernières actions limitées aux données tracées : rôles, remplacements, désactivations ;
- raccourcis : utilisateurs, créer, importer, remplaçants, agences, départements, services.

**[VALIDÉ] P-ADM (version 4) :** alerte lorsqu'un remplacement temporaire officiel expire dans les **7 jours**. Règles existantes respectées :
- remplacement **officiellement attribué** ;
- **périmètre autorisé** ;
- **date de fin réelle** ;
- remplacement **encore en vigueur** ;
- un remplacement expiré n'est **jamais** présenté comme actif.

## 8. SuperAdmin

**Fichiers :** `5b-superadmin.html` et `captures/5b-superadmin.png`.

| Réf. | **[VALIDÉ]** |
|---|---|
| F1 | Expérience distincte, adaptée à ses capacités |
| F2 | **Protections en base** : état réel (`information_schema`, même source que `gestok:verifier-protections-base`) |
| F3 | Comptes actifs = non désactivés et non bloqués ; bloqués et désactivés distincts (Q2) |
| F4 | Montant des commandes **validées non archivées**, **année civile de `validee_le`**, avec la **part livrée** (Q5) |
| F5 | Compteur **« Articles à paramétrer »** (Q3) |
| F6 | **Tendances sur 12 mois glissants** (demandes créées, commandes validées), valeurs visibles |
| F7 | Pas d'historique des blocages ; diagnostics reportés (comme E4 et E5) |
| F8 | Supervision seulement : aucune action opérationnelle sur le tableau de bord |
| F9 | Circuit en six cases cliquables (`consulter-toutes-demandes`) |

**[VALIDÉ] F-P1 (version 4) :**
- « Demandes clôturées » : **année civile en cours** ;
- tendances : **douze mois glissants**.

**[VALIDÉ] P-ADM :** même alerte des remplacements officiels en vigueur expirant dans les 7 jours que l'Admin (§ 7).

## 9. ValidateurDemande

**Fichiers :** `6-validateur-demande.html` et `captures/6-validateur-demande.png`.

| Réf. | **[VALIDÉ]** |
|---|---|
| G1 | Décision **uniquement depuis la fiche** |
| G2 | Seuil de **3 jours ouvrés** à cette étape (configurable, Q4-P1) ; départ du délai : `validation_gestionnaire` ou dernière `modification_quantites` (B-P1) |
| G3 | Circuit organisationnel en **six étapes**, limité aux informations accessibles selon ses droits existants |
| G4 | **Indicateur signalant les quantités modifiées avec motif** (badge dans la file) ; détail et historique sur la fiche |
| G5 | **Quatre indicateurs :** en attente de validation finale ; rejets finaux à corriger ; validées dans le mois ; délai moyen (30 jours, journal depuis le 29/11/2026) |
| G6 | **Aucun montant, aucun stock, aucun nombre global d'utilisateurs** |

**Périodes (Q7) :** mensuelles pour les indicateurs de validation. Aucune tendance n'est affichée.

## 10. ValidateurCommande

**Fichiers :** `7-validateur-commande.html` et `captures/7-validateur-commande.png`.

| Réf. | **[VALIDÉ]** |
|---|---|
| H1 | **Aucun mécanisme de rejet de commande** n'est créé : l'historique ne contient que les soumissions et les validations (`soumise_par`, `soumise_le`, `validee_par`, `validee_le`) |
| H2 | Décision **uniquement après consultation du détail** |
| H3 | **Pas de seuil de 3 jours** pour les commandes dans cette phase |
| H4 | Montant de l'année déterminé par **`validee_le`** ; commandes validées non archivées ; part livrée |
| H5 | **Réception réservée au Gestionnaire** : le ValidateurCommande ne réceptionne jamais |
| H6 | « À valider » = **`validation = 0`**, statut « Prête pour validation », non archivées. **Jamais le seul statut textuel** (après validation, le statut reste « Prête pour validation ») |
| H7 | Règle 3.6 maintenue : la personne qui a soumis ne valide pas |

**Périodes (Q7) :** « validées ce mois-ci » selon `validee_le`. Aucune tendance n'est affichée.

---

## 11. Q1 : utilisateurs multirôles

> **Question originale :** « Utilisateur à plusieurs rôles (par exemple Gestionnaire et Demandeur) : un tableau de bord par rôle principal avec des onglets, ou une page combinée ? »

**[VALIDÉ] Approche hybride :**
- tableau de bord du **rôle prioritaire** ;
- **synthèse personnelle « Mes demandes »**, limitée aux **demandes personnelles** de l'utilisateur ;
- **onglets** vers les autres espaces autorisés, avec **compteurs d'alerte**.

**[VALIDÉ] Ordre de priorité,** destiné **exclusivement** à déterminer le tableau de bord principal, **sans effet sur les permissions** :
1. SuperAdmin
2. Admin
3. Gestionnaire
4. ValidateurCommande
5. ValidateurDemande
6. Supérieur
7. Consultant
8. Demandeur

**[VALIDÉ] Q1-P1 (version 4) :** un onglet métier est affiché **uniquement si** les deux conditions sont réunies :
1. l'utilisateur possède le **rôle métier** correspondant ;
2. il possède les **capacités** nécessaires à cet espace.

Les capacités étendues d'un SuperAdmin ne lui attribuent donc **pas** automatiquement les espaces Gestionnaire ou ValidateurCommande.

**Garanties maintenues :**
- chaque espace est calculé côté serveur, seulement si la capacité est accordée ;
- l'onglet actif n'accorde aucun droit ; l'ordre de priorité et les onglets ne modifient jamais les permissions ;
- un espace n'hérite jamais des données d'un autre.

**Dans les maquettes :**

| Maquette | Onglets représentés |
|---|---|
| 2 à 7 | Bandeau d'onglets et synthèse « Mes demandes » |
| 6 | Compte cumulant les rôles ValidateurDemande et Supérieur : onglet « Supérieur » avec compteur |
| 5b | Le SuperAdmin n'affiche que son espace et « Mes demandes » (aucun autre rôle métier détenu) |

## 12. Questions Q2 à Q7 (textes originaux)

### Q2 : « "Utilisateurs" (actuel) : compter tous les comptes, ou seulement les actifs (hors bloqués et désactivés) ? »

**[VALIDÉ] :**
- comptes actifs = non désactivés (`desactive_le` vide) **et** non bloqués (`bloque = 0`) ;
- comptes actifs, bloqués et désactivés affichés séparément ;
- aucun historique des blocages n'est inventé.

**Concerne :** Admin (E6), SuperAdmin (F3).

### Q3 : « Stock critique : exclure les articles jamais paramétrés (seuil non défini) ? »

**[VALIDÉ] :**
- articles jamais paramétrés (`parametre_le` vide) **exclus** du calcul du stock critique, pour tous les tableaux de bord ;
- compteur distinct **« Articles à paramétrer »** pour le **Gestionnaire et le SuperAdmin** seulement, **pas** pour le Consultant.

### Q4 : « Délai d'alerte pour une demande en attente de décision : combien de jours ouvrés, et faut-il tenir compte des jours fériés ? »

**[VALIDÉ] :**
- **3 jours ouvrés** par défaut, du lundi au vendredi, hors jours fériés ;
- alertes affichées sur les **trois** tableaux de bord concernés : **Supérieur**, **Gestionnaire** et **ValidateurDemande** (décision définitive, complément de la version 4) ;
- seuil configurable **séparément pour chaque étape** ;
- **aucun seuil de retard pour le traitement des commandes.**

**[VALIDÉ] Jours fériés (décision du 30/11/2026) :** les jours fériés du Burkina Faso sont exclus du décompte. Ils proviennent d'une liste annuelle tenue à la main dans `config/tableaux_de_bord.php`, à partir des dates officiellement publiées (dates fixes, fêtes mobiles, toute journée déclarée chômée). Aucune date n'est calculée automatiquement. Voir `docs/RAPPORT_JOURS_FERIES.md`.

**Départ du délai (B-P1, validé) :**

| Étape | Départ |
|---|---|
| Supérieur | Dernière `soumission` ou `nouvelle_soumission` |
| Gestionnaire | `validation_superieur` |
| Validation finale | `validation_gestionnaire`, ou dernière `modification_quantites` |

**[VALIDÉ] Q4-P1 (version 4) :**
- seuils dans un **fichier de configuration** ;
- un seuil **indépendant par étape** de validation des demandes, valeur initiale **3 jours ouvrés** pour chacune ;
- **aucun écran d'administration** de cette configuration.

### Q5 : « Montant des commandes : réservé à l'Admin et au SuperAdmin, ou aussi au Gestionnaire ? Toutes les commandes non archivées, ou les seules commandes livrées ? »

**[VALIDÉ] :**
- visible **uniquement** par SuperAdmin, Gestionnaire et ValidateurCommande ;
- commandes **validées et non archivées** ;
- **année civile déterminée par `validee_le`** ;
- montant total validé et part déjà livrée ;
- **aucun montant pour l'Admin, le Supérieur, le Demandeur, le Consultant ni le ValidateurDemande.**

### Q6 : « Supérieur et ValidateurDemande : les retirer du tableau "global", comme le proposent les propositions 2 et 5 ? (Cela modifie l'affichage E10 validé.) »

**[VALIDÉ] :** retirer le Supérieur et le ValidateurDemande de la capacité `voir-tableau-de-bord-global` **lors de l'implémentation de leurs tableaux de bord dédiés**.

**Appliqué en phase 2** (implémentation des tableaux de bord dédiés) : `Capacites.php` ne donne plus `voir-tableau-de-bord-global` au Supérieur ni au ValidateurDemande. Voir `docs/RAPPORT_TABLEAUX_DE_BORD_PHASE2.md`.

### Q7 : « Graphiques mensuels : année civile en cours, ou 12 derniers mois glissants ? (Corrigé provisoirement en année civile en cours.) »

**[VALIDÉ] :**

| Tableau de bord | Périodes |
|---|---|
| Demandeur | Clôturées : année civile |
| Supérieur | Indicateur mensuel ; délai moyen sur 30 jours |
| Gestionnaire | Mouvements : 6 mois glissants ; montant : année civile (`validee_le`) |
| Consultant | Courbes : 12 mois glissants ; indicateurs de flux : période des filtres (D-P1) ; articles critiques : état actuel |
| SuperAdmin | Demandes clôturées : année civile en cours ; tendances : 12 mois glissants (F-P1) |
| ValidateurDemande, ValidateurCommande | Indicateurs mensuels ; 12 mois glissants pour d'éventuelles tendances (aucune dans les maquettes) |
| Admin | Aucun graphique sans besoin confirmé |

**Rappel :** le tableau de bord **actuel** de l'application (`DashboardController::parMoisAnneeEnCours`) reste en année civile provisoire jusqu'à l'implémentation.

## 13. Ambiguïtés restantes

**Aucune.** Les sept points ouverts de la version 3 sont arbitrés dans la version 4 :

| Réf. | Décision finale | § |
|---|---|---|
| C-Q1 | Zone financière distincte ; six indicateurs ; pas de septième carte | 5 |
| A-P1 | Trois champs pour les collègues ; « Dernières activités » conservée, limitée à ses demandes | 3 |
| D-P1 | Flux selon la période des filtres ; articles critiques à l'état actuel | 6 |
| F-P1 | Clôturées sur l'année civile en cours ; tendances sur 12 mois glissants | 8 |
| Q1-P1 | Onglet métier = rôle **et** capacités | 11 |
| Q4-P1 | Fichier de configuration, un seuil par étape, 3 jours ouvrés, aucun écran de réglage | 12 |
| P-ADM | Alerte à 7 jours, remplacements officiels en vigueur seulement | 7 et 8 |

## 14. Points d'attention conservés

| N° | Point |
|---|---|
| I3 | Après validation, une commande garde le statut « Prête pour validation ». Les indicateurs s'appuient sur `validation` et `livraison` (H6). Observation, **non modifiée** |
| I5 | Blocages non tracés : rien n'est affiché (E4) |
| I6 | Diagnostics disponibles seulement en commande Artisan : reportés (E5) |
| I7 | Le ValidateurDemande garde son accès existant aux états par le menu ; le tableau de bord n'affiche aucune donnée de stock ni de valeur (G6) |
| I8 | Délais moyens fiables seulement depuis le 29/11/2026 (B3, G5) |
| I9 | Q6 modifie une capacité existante (`voir-tableau-de-bord-global`) : à appliquer et à tester lors du développement seulement |

## 15. Maquettes

Point d'entrée : `docs/maquettes-tableaux-de-bord/index.html`.
- Données **fictives** ; fichiers isolés de l'application.
- Bandeau « MAQUETTE version 4 : décisions finales du 30/11/2026 intégrées » sur les huit maquettes.
- Vérifiées sans débordement horizontal à 1366 px et à 390 px ; captures régénérées.

| N° | Rôle | Maquette | Capture | Changements de la version 4 |
|---|---|---|---|---|
| 1 | Demandeur | `1-demandeur.html` | `captures/1-demandeur.png` | Trois champs transmis pour les collègues ; « Dernières activités » marquée « journal de vos demandes » |
| 2 | Supérieur | `2-superieur.html` | `captures/2-superieur.png` | Seuil par étape dans un fichier de configuration ; départ du délai précisé |
| 3 | Gestionnaire | `3-gestionnaire.html` | `captures/3-gestionnaire.png` | « Zone financière » ; C-Q1 tranché ; alerte de retard de l'étape « Gestionnaire » (complément Q4) |
| 4 | Consultant | `4-consultant.html` | `captures/4-consultant.png` | Indicateurs de flux « sur la période choisie » ; articles critiques « état actuel, indépendant de la période » |
| 5 | Admin | `5a-admin.html` | `captures/5a-admin.png` | Alerte P-ADM : remplacement officiel, date de fin réelle, en vigueur |
| 6 | SuperAdmin | `5b-superadmin.html` | `captures/5b-superadmin.png` | Clôturées sur l'année civile en cours ; alerte P-ADM ; règle Q1-P1 rappelée |
| 7 | ValidateurDemande | `6-validateur-demande.html` | `captures/6-validateur-demande.png` | Départ du délai et seuil configurable ; onglet « Supérieur » justifié par le rôle détenu |
| 8 | ValidateurCommande | `7-validateur-commande.html` | `captures/7-validateur-commande.png` | Règle Q1-P1 rappelée |
| — | Version 1 commune, remplacée | `5-administration.html` | `captures/5-administration.png` | Inchangée (conservée pour mémoire) |

## 16. Contrôle de cohérence (document et maquettes)

| Vérification | Résultat |
|---|---|
| Huit tableaux de bord représentés | Oui (§ 3 à 10, § 15) |
| Aucune étiquette [PROPOSITION] ni [À ARBITRER] restante dans le récapitulatif et les sections | Vérifié |
| Gestionnaire : six indicateurs exactement, montant dans une zone financière distincte | Conforme dans `3-gestionnaire.html` |
| Demandeur : zone collègues limitée au numéro, au nom et à la date de livraison ; « Dernières activités » limitée à ses demandes | Conforme dans `1-demandeur.html` |
| Consultant : entrées, sorties, commandes réceptionnées et demandes clôturées sur la période choisie ; articles critiques à l'état actuel ; pas de compteur « à paramétrer » | Conforme dans `4-consultant.html` |
| Admin : aucune synthèse des demandes, commandes, états ou montants ; pas de protections ; pas de graphique ; alerte P-ADM | Conforme dans `5a-admin.html` |
| SuperAdmin : protections, montant selon `validee_le` et part livrée, articles à paramétrer, clôturées sur l'année civile, tendances sur 12 mois, alerte P-ADM, aucun onglet Gestionnaire ou ValidateurCommande | Conforme dans `5b-superadmin.html` |
| Montant absent des tableaux du Demandeur, du Supérieur, du Consultant, de l'Admin et du ValidateurDemande | Conforme |
| Seuil de 3 jours : demandes seulement (Supérieur, Gestionnaire, ValidateurDemande) ; pas sur les commandes (Gestionnaire, ValidateurCommande) | Conforme |
| Aucun bouton de décision sur les tableaux de bord du Supérieur, du ValidateurDemande et du ValidateurCommande | Conforme (« Voir le détail ») |
| ValidateurCommande : aucun rejet, aucune réception, compteur fondé sur `validation = 0` | Conforme |
| Onglets et synthèse « Mes demandes » (Q1, Q1-P1) | Maquettes 2 à 7 ; maquette 1 sans onglet (rôle unique) |
| Aucun fichier modifié hors de `docs/` | Vérifié (`git status`) |

## 17. Confirmation

Cette version 4 ne modifie **aucun** code applicatif :
- aucune route, permission, capacité, politique, migration, donnée ;
- aucun contrôleur, modèle, service ni vue de l'application ;
- aucun circuit métier ;
- aucune nouvelle fonctionnalité.

**Seuls ce dossier et les maquettes isolées sont modifiés ou créés.** Aucun commit, push, fusion ni déploiement.

**Suite :** le dossier version 4 a été validé ; le développement a été réalisé en phase 2 (`docs/RAPPORT_TABLEAUX_DE_BORD_PHASE2.md`).

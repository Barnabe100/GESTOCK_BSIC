# GESTOK — Notes de version « finalisation 2026 »

Branche `feature/gestok-finalisation-globale-dec2026`, partie de `23ef22e`. Procédure de déploiement : `docs/DEPLOIEMENT_FINALISATION_2026.md`.

## Socle technique (E1)

- **Laravel 10.50 → 13.48** ; PHP **8.3** minimum ; PHPUnit 12 ; Carbon 3 ; Symfony 7.4. Spatie Permission conservé en 6.25 (compatible Laravel 13 ; une montée en 7.x serait un chantier distinct). Maatwebsite Excel 3.1.70, DomPDF 3.1.
- Sanctum retiré (aucune route d'API ni jeton utilisé) ; `routes/api.php` vide.
- Durcissements Laravel 13 : protection CSRF avec contrôle de l'origine (`PreventRequestForgery`), sessions sérialisées en JSON (les sessions ouvertes sont invalidées à la mise à jour), cache sans désérialisation d'objets.
- Frontend : Vite 8 et `laravel-vite-plugin` 3 ; `npm audit` sans vulnérabilité.
- Interface et messages de validation en français (`lang/fr`, `APP_LOCALE=fr`).
- Refus de suppression d'un élément encore référencé (erreur SQL 1451) : message clair au lieu d'une page d'erreur.
- Journal des mouvements de stock paginé côté serveur, avec filtres (article, type, période).
- Page « Mon compte » intégrée à l'interface GESTOK (nom, changement volontaire du mot de passe).
- Nettoyage : vues « copy », brouillons, doublon de route `users`, vues Breeze inutilisées.
- Index `(archiver, statut)` sur `demandes` et `commandes`.

## Demandes (E2)

- Validation côté serveur de l'objet (obligatoire, 255 caractères) et de la description (5 000).
- Modifications des lignes après soumission journalisées (ajout, modification, retrait).
- Archivage par le SuperAdmin avec **motif obligatoire**, journalisé ; **interdit après livraison**.
- Règle du Lot 2 inchangée : les quantités accordées ne sont jamais réinitialisées automatiquement.

## Commandes — lot I (E3)

- Clôture d'une commande validée par le **Validateur commande** : **solde** (une partie reçue) ou **annulation** (rien reçu), motif obligatoire, reliquats consignés au journal, **aucun mouvement de stock**.
- Aucune réception possible après clôture ; onglet « Clôturées » ; le Consultant voit les commandes soldées, pas les annulées.
- Archivage motivé d'une commande non validée.
- A1 inchangée : seul le Gestionnaire réceptionne.
- Compteurs « à réceptionner » des tableaux de bord : les commandes closes sont exclues (correction).

## Organisation et référentiels — lot J (E4)

- Archivage et réactivation des départements et services, refusés tant que des comptes ou dossiers actifs y sont rattachés.
- Archivage des articles (avertissement s'il reste du stock ; refus s'il reste des engagements), des catégories et des types d'article contrôlé.
- Journal immuable `historique_referentiels`.
- `departements.agence_id` et `services.departement_id` passent en `RESTRICT` (contrôle préalable des types et des orphelins).

## Continuité et comptes — lot K, C6 (E5)

- Refus de retirer, désactiver, bloquer ou supprimer le **dernier titulaire actif** d'un rôle de décision (Gestionnaire, validateurs, Admin, SuperAdmin).
- Page « Continuité » (administration) et commande `gestok:continuite` : rôles sans titulaire ou à titulaire unique, dossiers bloqués, inventaires sans validateur distinct.
- Journal immuable `historique_comptes` : modifications de compte, blocage, déblocage, désactivation, réactivation, réinitialisations de mot de passe.

## Inventaires — D-01d (E6)

- État d'inventaire en PDF et en Excel (valeurs figées, sans valorisation).
- Alerte des reliquats de commandes sur les articles inventoriés à l'écran de validation.
- Espaces de tableau de bord distincts pour le Contrôleur de stock et le Validateur d'inventaire (les tableaux R-4 ne sont pas modifiés).

## Traçabilité — L1 (E7)

- Modifications sensibles des articles (code, libellé, rattachements, prix, seuil, stock initial), catégories, types, fournisseurs, départements et services journalisées (avant / après).
- Journal d'audit consolidé, en lecture seule (accès : rôle `JournalAudit`, voir plus bas).

## Notifications — L2 (E8)

- Notifications internes (cloche, page « Notifications ») émises après validation de la transaction ; destinataires : comptes actifs détenant la capacité de l'étape suivante, jamais l'auteur, jamais le Consultant ; non-auto-validation des inventaires respectée.
- Relances quotidiennes des demandes en retard (`gestok:relances`, planifiée les jours ouvrés à 07:45) : une par jour et par dossier, **aucune clôture automatique**.
- Courriel facultatif, désactivé par défaut (`GESTOK_NOTIFICATIONS_COURRIEL`).

## Mission complémentaire (levée des arbitrages)

- **Archivage des référentiels** (articles, catégories, types d'article, départements, services) : **motif obligatoire**, contrôlé côté serveur (vide ou espaces refusés, 1 000 caractères au plus), consigné au journal des référentiels avec l'auteur, la date, le référentiel, l'enregistrement et l'action ; refus sans aucune modification ; réactivation toujours tracée, sans motif obligatoire.
- **Clôture des commandes** : vérifiée conforme à A-18 (Validateur commande, rôle et permission `valider-commande` exigés) ; pas de SuperAdmin ; A1 inchangée ; tests complétés.
- **Listes des demandes** (toutes les demandes, mes demandes, demandes de l'entité, onglets « Réceptionnées » et « Validées ») : pagination côté serveur (50 par page) et filtres exécutés en base (recherche numéro/objet, statut, période), périmètres inchangés.
- **Tests liés au nom de la base** : remplacement du nom figé `gestok_test` par la règle d'isolement des bases de test (suffixe `_test`, environnement `testing`).
- **Sessions JSON** : conséquences et consignes de reconnexion détaillées dans la procédure de déploiement (§ 2 bis).

## Ergonomie et gestion des accès

- **Mon profil** (prénom, nom ; e-mail, rattachement et rôles en lecture seule) et **Mon compte** (changement du mot de passe uniquement, mot de passe actuel exigé, nouveau mot de passe différent de l'actuel) sont séparés ; la fiche personnelle (`users.edit`) ne permet plus aucune modification et renvoie vers ces deux rubriques ; changements journalisés (historique des comptes).
- **Ajout d'un article** à une demande ou à une commande : aucun article présélectionné (« Sélectionner un article... ») ; quantité, prix et bouton « Ajouter » actifs seulement après le choix ; une ligne sans article est refusée par le serveur avec un message.
- **Journal d'audit** : remplacé par le rôle `JournalAudit` (voir « Interface, horodatage, agences et rôles »).
- **Listes de sélection** : configuration Select2 commune (`assets/js/gestok-select.js`) : textes indicatifs, recherche insensible aux accents, textes en français, curseur dans la recherche, style aligné sur les champs Bootstrap ; listes longues restées natives désormais avec recherche (fournisseur de la modification d'une commande, suppléance, filtre article des mouvements).

## Interface, horodatage, agences et rôles

- **Rôle `JournalAudit`** : seul accès au journal d'audit (lecture de tous les domaines). Par défaut, personne n'y accède, Admin et SuperAdmin compris ; attribution et retrait par un administrateur habilité, dans la gestion des utilisateurs (création comme modification), tracés dans l'historique des rôles. L'accès individuel par permission et la page « Accès au journal d'audit » de la version précédente sont supprimés.
- **Création d'un utilisateur** : rôles affichés et attribués dès la création (« Demandeur » toujours attribué, décision E11 ; « SuperAdmin » par un SuperAdmin seulement), tracés.
- **Horodatage** : une date seule n'est plus jamais affichée avec une heure fabriquée (« 00:00 ») ; les étapes d'une demande affichent l'heure exacte de l'opération lue dans le journal ; commande de diagnostic `gestok:diagnostic-horodatage` (lecture seule).
- **Agences** : type « Agence » par défaut à la création, « Siège » sur choix explicite, valeur inconnue refusée ; entités existantes inchangées.
- **Interface** : colonnes « Actions » alignées par un organiseur commun (`assets/js/gestok-interface.js`) ; pied de page professionnel dans la zone de travail (suit la barre latérale, responsive, version affichée seulement si `GESTOK_VERSION` est définie) ; recherche intégrée aux listes de référentiels (catégorie, type d'article, agence, département, service, fournisseur) ; scripts de page émis une seule fois (ils l'étaient aussi dans l'en-tête, avant jQuery).

## Nouvelles migrations

| Migration | Objet |
|---|---|
| `2026_12_20_000001_ajouter_les_index_des_listes` | index des listes (idempotent) |
| `2026_12_20_000002_creer_les_journaux_des_referentiels_et_des_comptes` | tables `historique_referentiels`, `historique_comptes` |
| `2026_12_20_000003_proteger_les_rattachements_organisationnels` | clés organisationnelles en `RESTRICT` |
| `2026_12_20_000004_creer_la_table_des_notifications` | table `notifications` |
| `2026_12_20_000005_creer_le_role_journal_audit` | rôle `JournalAudit` et sa permission ; aucun accès implicite, aucune attribution automatique |

## Arbitrages conservateurs (à confirmer par le métier)

1. Clôture des commandes réservée au Validateur commande disposant de la permission `valider-commande`, sans attribution automatique au SuperAdmin — arbitrage A-18 **validé**.
2. ~~Archivage des référentiels sans motif obligatoire~~ : **levé** — motif obligatoire pour tout archivage de référentiel (mission complémentaire).
3. Statut « En attente accord demandeur » conservé ; seule la suppression directe d'une ligne de demande (`destroyArticle`) est retirée.
4. Listes historiques des demandes et journal des mouvements paginés côté serveur ; commandes, articles et référentiels conservés côté navigateur (volume borné, nombre de requêtes constant vérifié).
5. Alertes de continuité sur une page dédiée, hors tableaux de bord R-4.
6. Spatie Permission maintenu en 6.x.

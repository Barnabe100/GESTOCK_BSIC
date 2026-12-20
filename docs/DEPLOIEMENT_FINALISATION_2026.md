# GESTOK — Déploiement de la version « finalisation 2026 » (Laravel 13)

Branche : `feature/gestok-finalisation-globale-dec2026`. Notes de version : `docs/NOTES_DE_VERSION_FINALISATION_2026.md`.

> **Ce document est une procédure, pas une validation.** Rien de ce qui suit n'a été exécuté sur `ges_stock` ni sur le serveur de production. Chaque étape doit être réalisée par l'équipe habilitée, après autorisation explicite, sauvegarde vérifiée et, de préférence, après une répétition complète sur une copie restaurée de `ges_stock`.

## 1. Prérequis du serveur (à vérifier avant toute intervention)

| Élément | Exigence | Contrôle |
|---|---|---|
| PHP (ligne de commande **et** serveur web) | **8.3 ou plus** (Laravel 13) | `php -v` et `phpinfo()` |
| Extensions PHP | `intl`, `pdo_mysql`, `mbstring`, `openssl`, `fileinfo`, `gd` (PDF), `zip` (Excel) | `php -m`, puis `php artisan gestok:verifier-prerequis` |
| Composer | 2.x | `composer --version` |
| Node.js / npm | Node 20.19 ou 22.12 et plus (Vite 8), seulement là où les ressources sont compilées | `node -v` |
| Base | MySQL 8.0.46 (`ges_stock`) ; droits de création de déclencheurs du compte de migration (voir § 4 bis de `PROCEDURE_MISE_A_JOUR_GESTOK.md`) | `SELECT VERSION();` |
| Tâche planifiée | une entrée cron `* * * * * php /chemin/artisan schedule:run` (relances quotidiennes) | à installer par l'équipe système |
| Messagerie | facultative : le canal courriel des notifications est **désactivé par défaut** | `GESTOK_NOTIFICATIONS_COURRIEL` |

Si PHP 8.3 n'est pas disponible sur le serveur, **ne pas déployer** : la version précédente (Laravel 10) doit rester en place.

## 2. Nouvelles variables d'environnement (facultatives)

À ajouter au `.env` **par l'équipe habilitée** seulement si la valeur par défaut ne convient pas. Valeurs données à titre d'exemple, sans secret :

```dotenv
APP_LOCALE=fr
SESSION_SERIALIZATION=json
GESTOK_NOTIFICATIONS_COURRIEL=false
```

- `SESSION_SERIALIZATION=json` (défaut) : durcissement de Laravel 13 (les sessions ne sont plus désérialisées en objets PHP). **Conséquence : toutes les sessions ouvertes avant la mise à jour sont invalidées.** Voir le § 2 bis.

### 2 bis. Sessions : conséquences pour les utilisateurs

- **Ce qui se passe** : une session ouverte avec l'ancienne version (format PHP) n'est pas relue au format JSON ; elle est simplement ignorée, **sans erreur**. L'utilisateur arrive sur la page de connexion et se reconnecte avec son identifiant et son mot de passe habituels. Ce comportement est couvert par le test `F6SessionsJsonTest`.
- **Tous les utilisateurs sont concernés** : GESTOK ne propose pas la connexion persistante (« se souvenir de moi »), aucun utilisateur n'est donc reconnecté automatiquement.
- **Ce qui est perdu** : uniquement l'état de navigation de la session en cours (connexion, jeton du formulaire, messages affichés une fois, page demandée avant connexion). Un formulaire laissé ouvert avant la mise à jour et envoyé après sera refusé (session expirée) et devra être ressaisi.
- **Ce qui n'est pas touché** : aucune donnée métier ni donnée de compte n'est stockée en session. Demandes, commandes, stocks, mouvements, inventaires, comptes, rôles et mots de passe sont en base et ne sont pas modifiés par ce changement.
- **Aucune action technique** n'est nécessaire sur les fichiers ou la table des sessions : les anciennes sessions expirent d'elles-mêmes. Ne pas revenir à `SESSION_SERIALIZATION=php` pour éviter la reconnexion.
- **Message à diffuser** avant l'intervention (§ 3) : « Après la mise à jour du [date], vous devrez vous reconnecter à GESTOK. Enregistrez vos saisies en cours avant [heure]. »
- `GESTOK_NOTIFICATIONS_COURRIEL=true` n'a de sens qu'une fois la messagerie (`MAIL_*`) configurée et testée. Sinon, les notifications restent internes (cloche et page « Notifications »).

## 3. Sauvegarde (obligatoire)

1. Prévenir les utilisateurs (message du § 2 bis : reconnexion obligatoire après la mise à jour, saisies en cours à enregistrer avant l'heure annoncée) ; choisir une plage sans activité.
2. Mettre l'application en maintenance : `php artisan down`.
3. Sauvegarder la base complète, avec routines et déclencheurs :

   ```bash
   mysqldump --single-transaction --routines --triggers --events ges_stock > ges_stock_AAAAMMJJ_HHMM.sql
   ```

4. Vérifier la sauvegarde : taille non nulle, fin de fichier `-- Dump completed`, et idéalement restauration d'essai sur une base jetable.
5. Sauvegarder aussi le code déployé actuel (archive du répertoire, hors `vendor/` et `node_modules/`) et le fichier `.env`, sans le diffuser.

## 4. Vérifications avant migration (lecture seule)

```bash
php artisan migrate:status
```

État attendu sur `ges_stock` au moment de la rédaction (à reconfirmer) :

- `2026_12_19_000001_creer_le_parametrage_des_jours_feries` : **Ran** (lot JF, lot 9) ;
- `2026_12_17_000004_aligner_le_type_de_articles_type_article_id` : **Pending** ;
- `2026_12_18_000001_proteger_les_mouvements_de_stock_en_base` (H2e) : **Pending**, **partiellement appliquée** (deux clés déjà en `RESTRICT`) ;
- `2026_12_20_000001` à `2026_12_20_000005` : **Pending** (nouvelles).

```bash
php artisan gestok:verifier-prerequis
```

```bash
php artisan gestok:verifier-protections-base
```

Avant H2e, la seconde commande signale les protections manquantes : c'est attendu. Noter son résultat pour comparaison.

## 5. Mise à jour du code et des dépendances

```bash
git fetch origin
```

```bash
git checkout <branche ou étiquette validée>
```

```bash
composer install --no-dev --optimize-autoloader
```

```bash
npm ci
```

```bash
npm run build
```

`public/build` n'est pas versionné : la compilation est obligatoire (ou ses fichiers doivent être copiés depuis un poste de compilation).

## 6. Migrations — ordre impératif

Chaque migration est lancée **seule**, avec `--path`, pour obtenir un lot distinct par étape. Ne jamais utiliser `migrate:fresh`, `migrate:refresh` ni un `migrate:rollback` global.

1. Alignement du type de `articles.type_article_id` (**toujours avant H2e**) :

   ```bash
   php artisan migrate --path=database/migrations/2026_12_17_000004_aligner_le_type_de_articles_type_article_id.php
   ```

2. Protections en base du stock (H2e) — procédure détaillée et reprise après l'erreur 3780 : § 4 bis de `PROCEDURE_MISE_A_JOUR_GESTOK.md` :

   ```bash
   php artisan migrate --path=database/migrations/2026_12_18_000001_proteger_les_mouvements_de_stock_en_base.php
   ```

   puis `php artisan gestok:verifier-protections-base` doit renvoyer **0**. Sinon : arrêt, analyse, pas de remise en service.

3. Index des listes (additif, idempotent) :

   ```bash
   php artisan migrate --path=database/migrations/2026_12_20_000001_ajouter_les_index_des_listes.php
   ```

4. Journaux des référentiels et des comptes (nouvelles tables) :

   ```bash
   php artisan migrate --path=database/migrations/2026_12_20_000002_creer_les_journaux_des_referentiels_et_des_comptes.php
   ```

5. Lot J — rattachements organisationnels en `RESTRICT` (`departements.agence_id`, `services.departement_id`). La migration vérifie d'abord les types et l'absence de références orphelines ; si une précondition échoue, **rien n'est modifié** et le message indique les lignes à corriger :

   ```bash
   php artisan migrate --path=database/migrations/2026_12_20_000003_proteger_les_rattachements_organisationnels.php
   ```

6. Table des notifications :

   ```bash
   php artisan migrate --path=database/migrations/2026_12_20_000004_creer_la_table_des_notifications.php
   ```

   Rôle `JournalAudit` (journal d'audit) : le rôle est créé avec la permission `consulter-journal-audit`, retirée de tout autre rôle et de toute attribution individuelle. **Après cette migration, personne ne consulte le journal d'audit, pas même l'Admin ou le SuperAdmin** : un administrateur habilité attribue ensuite le rôle `JournalAudit` aux seules personnes désignées, dans la gestion des utilisateurs (attribution tracée dans l'historique des rôles) :

   ```bash
   php artisan migrate --path=database/migrations/2026_12_20_000005_creer_le_role_journal_audit.php
   ```

7. Contrôle : `php artisan migrate:status` ne doit plus afficher aucune migration **Pending**.

## 7. Rôles, permissions et caches

```bash
php artisan db:seed --class=RolesAndPermissionsSeeder
```

```bash
php artisan permission:cache-reset
```

```bash
php artisan optimize:clear
```

Puis, si les caches sont utilisés en production : `php artisan config:cache`, `php artisan route:cache`, `php artisan view:cache`. Redémarrer PHP-FPM ou le serveur web (OPcache).

## 8. Vérifications après déploiement (avant remise en service)

Lecture seule :

```bash
php artisan gestok:verifier-prerequis
```

```bash
php artisan gestok:verifier-protections-base
```

```bash
php artisan gestok:continuite
```

```bash
php artisan gestok:diagnostic-horodatage
```

```bash
php artisan gestok:relances --simulation
```

```bash
php artisan gestok:stock:diagnostic-coherence --csv=diagnostic_coherence.csv --mouvements-csv=mouvements_signales.csv
```

- `gestok:verifier-protections-base` : code **0** exigé.
- `gestok:continuite` : code 1 si un rôle de décision n'a aucun titulaire actif ; attribuer les rôles manquants avant la remise en service (au moins deux Gestionnaires actifs recommandés, un contrôleur et un validateur d'inventaire distincts).
- `gestok:relances --simulation` : n'envoie rien ; vérifie que la commande s'exécute.
- `gestok:diagnostic-horodatage` (lecture seule) : types réels des colonnes de dates ; code 1 si une colonne censée contenir une heure (par exemple `demandes.date_reception`) est de type `DATE` dans la base. L'affichage reste juste (heure lue dans le journal de l'opération, jamais d'heure fabriquée), mais l'heure n'est pas conservée dans la colonne : correction du type à planifier et valider, jamais automatique.
- Attribuer le rôle `JournalAudit` aux personnes désignées (aucun accès au journal sinon).
- Diagnostic de cohérence : comparer avec le résultat antérieur ; aucun nouvel écart ne doit apparaître.

Contrôles fonctionnels avec un compte de test habilité :

1. Reconnexion d'un compte qui était connecté avant la mise à jour (retour à la page de connexion sans erreur, puis accès normal) ; page « Mon compte », changement de mot de passe.
2. Tableau de bord de chaque rôle (aucune erreur).
3. Création et soumission d'une demande ; validation par le supérieur ; notification reçue par le Gestionnaire.
4. Commande : soumission, validation, réception par le Gestionnaire (A1) ; journal des mouvements filtré.
5. Un état de stock et un état des demandes en PDF et en Excel ; état d'inventaire PDF/Excel si un inventaire existe.
   - Archivage d'un référentiel de test : refus sans motif, puis archivage avec motif visible au journal d'audit.
   - Listes des demandes : pagination et filtres (recherche, statut, période).
6. Journal d'audit (SuperAdmin), page « Continuité » (administration).

## 9. Conditions de remise en service

La remise en service (`php artisan up`) n'est autorisée que si **toutes** les conditions suivantes sont réunies :

- sauvegarde vérifiée (§ 3) ;
- aucune migration en attente ; `gestok:verifier-protections-base` = 0 ;
- `gestok:verifier-prerequis` = 0 ;
- aucune alerte critique de `gestok:continuite` (ou alerte acceptée par écrit par le responsable) ;
- contrôles fonctionnels du § 8 réussis, reconnexion comprise ;
- aucune erreur nouvelle dans `storage/logs/laravel.log`.

Sinon : laisser l'application en maintenance, analyser ; en dernier recours, restaurer la sauvegarde **et** le code précédent ensemble (la version Laravel 10 ne doit pas fonctionner sur un schéma partiellement migré sans analyse).

Après la remise en service, rappeler aux utilisateurs qu'ils doivent se reconnecter (§ 2 bis).

## 10. Tâche planifiée et messagerie (après remise en service)

- Cron (équipe système) : `* * * * * cd /chemin/gestok && php artisan schedule:run >> /dev/null 2>&1`. Sans lui, aucune relance automatique n'est envoyée ; le reste fonctionne.
- Les relances (`gestok:relances`) partent les jours ouvrés à 07:45, une fois par jour et par dossier, et **ne modifient ni ne clôturent aucun dossier**.
- Messagerie : configurer `MAIL_*` puis passer `GESTOK_NOTIFICATIONS_COURRIEL=true` seulement après un envoi d'essai réussi. Une panne de messagerie n'interrompt jamais une opération métier (l'erreur est journalisée).

# GESTOK — Procédure après récupération d'une nouvelle version

À suivre après chaque `git pull` (ou déploiement d'une nouvelle version), **dans l'ordre**.

> **Production :** aucune migration, aucun seeder et aucune régularisation ne doivent être lancés en production sans **autorisation explicite** et sans **sauvegarde préalable vérifiée**. Les commandes de contrôle (étapes 1, 2 et 7) sont en lecture seule.

> **Protections en base (H2e) :** une migration réussie **ne suffit pas**. Les protections du stock (déclencheurs et clés `RESTRICT`) doivent aussi être vérifiées par `php artisan gestok:verifier-protections-base`, qui doit renvoyer le code 0. Une mise à jour dont cette vérification échoue n'est **pas** validée. Voir le § 4 bis. Cette procédure décrit ce qu'il faut faire ; elle ne constitue pas une validation de l'environnement de production, qui reste à réaliser sur place.

> **Version « finalisation 2026 » (Laravel 13, PHP 8.3 minimum) :** suivre `docs/DEPLOIEMENT_FINALISATION_2026.md`, qui complète cette procédure (prérequis PHP 8.3, `npm ci && npm run build`, ordre des migrations `2026_12_17_000004` → `2026_12_18_000001` → `2026_12_20_000001` à `000005`, tâche planifiée `schedule:run`, sessions JSON, conditions de remise en service).

L'audit global des états (`docs/AUDIT_GLOBAL_ETATS_GESTOK.md`) a montré que le message « Une erreur technique est survenue pendant la génération de l'état… » apparaît quand l'une de ces étapes est omise. L'extension `intl` absente et des migrations non appliquées en sont les causes principales.

## 1. Vérifier l'extension PHP `intl` (ligne de commande ET serveur web)

Le classement des états l'exige ; `composer install` refuse de s'exécuter sans elle.

- Ligne de commande :

  ```bash
  php -m
  ```

  `intl` doit figurer dans la liste.
- Serveur web (Apache, PHP-FPM, XAMPP, WAMP…) : il utilise souvent **un autre `php.ini`**. Le repérer avec `php --ini` (pour la ligne de commande) et la page `phpinfo()` (pour le serveur web). Dans le `php.ini` du serveur web, activer `extension=intl` (sous Windows : `extension=php_intl.dll` ou `extension=intl`), puis **redémarrer le serveur web**.
- Contrôle global :

  ```bash
  php artisan gestok:verifier-prerequis
  ```

  Code retour 0 si tout est présent, 1 sinon. La commande ne modifie rien.

## 2. Vérifier le statut des migrations

```bash
php artisan migrate:status
```

`gestok:verifier-prerequis` liste aussi les migrations en attente. Une base non migrée provoque des erreurs, par exemple `Unknown column 'source_type'` sur les états des demandes, ou `Unknown column 'cout_stock_initial_fige_le'` à la réception, à la livraison ou à la mise au rebut.

Lots A à D (décembre 2026) : une migration additive, `2026_12_14_000001_creer_le_journal_des_commandes` (table `historique_commandes`). Sans elle, la soumission, le rejet et la validation des commandes échouent (`Table 'historique_commandes' doesn't exist`) : le journal est écrit dans la même transaction, donc rien n'est enregistré à moitié.

Lot F : migration `2026_12_15_000001_rendre_facultatifs_les_codes_des_categories_et_services` (codes des catégories et des services facultatifs, aucune donnée modifiée). Sans elle, la création d'une catégorie ou d'un service échoue, car le formulaire ne demande plus de code.

Lot G : migration `2026_12_16_000001_rendre_facultatif_le_code_des_fournisseurs` (code fournisseur facultatif, aucune donnée modifiée). Sans elle, la création d'un fournisseur échoue, car le formulaire ne demande plus de code.

## 3. Installer les dépendances

```bash
composer install
```

En production, ajouter `--no-dev --optimize-autoloader`.

Ressources de l'interface (Vite 8, Node 20.19 ou 22.12 et plus) — `public/build` n'est pas versionné :

```bash
npm ci
```

```bash
npm run build
```

## 4. Sauvegarder, puis appliquer les migrations (après validation)

1. Sauvegarder la base, par exemple : `mysqldump --single-transaction --routines --triggers <base> > sauvegarde_AAAAMMJJ.sql`. Vérifier que le fichier est complet.
   Lorsque le module de sauvegarde est installé et configuré ([`SAUVEGARDE_RESTAURATION_GESTOK.md`](SAUVEGARDE_RESTAURATION_GESTOK.md)), utiliser de préférence `php artisan gestok:sauvegarde:creer --motif="Avant mise à jour" --protegee` (archive chiffrée, vérifiée automatiquement), puis une restauration d'essai `php artisan gestok:restauration:essai <ulid> --appliquer`.
2. Valider l'environnement : bonne base dans `.env`, étape 1 conforme.
3. Appliquer :

   ```bash
   php artisan migrate
   ```

   Les migrations de GESTOK sont additives ; aucune ne supprime de données.

## 4 bis. Protections en base du stock (H2e) : prérequis, migration et vérification

La migration `2026_12_18_000001_proteger_les_mouvements_de_stock_en_base` installe des protections **obligatoires** :
- deux déclencheurs sur `mouvement_stocks` : `mouvements_modification_interdite` (`BEFORE UPDATE`) et `mouvements_suppression_interdite` (`BEFORE DELETE`) ; un mouvement de stock n'est plus jamais modifié ni supprimé, même par SQL direct ;
- trois clés étrangères passées de `CASCADE` à `RESTRICT` : `mouvement_stocks.article_id`, `articles.categorie_id`, `articles.type_article_id` ; un article, une catégorie ou un type encore référencé ne peut plus être supprimé, et aucune cascade n'efface le journal des mouvements ;
- elle recrée aussi les deux déclencheurs historiques (`mouvements_origine_immuable`, `demandes_interdire_suppression_si_mouvements`) s'ils sont absents ou non conformes.

**Contrairement à la migration historique de 2026-11-30, elle ne tolère aucun échec** : moteur trop ancien, références orphelines, **types de colonnes incompatibles**, privilège manquant ou protection non conforme après installation interrompent `php artisan migrate` avec un message explicite, et la migration n'est pas enregistrée. GESTOK ne modifie jamais les variables du serveur ni les privilèges.

**Migration préalable d'alignement** `2026_12_17_000004_aligner_le_type_de_articles_type_article_id`, exécutée avant H2e :
- sur les bases installées avant le 31/07/2026, la colonne `articles.type_article_id` a pu être créée hors des migrations, en `BIGINT` **signé**, alors que `type_articles.id` est en `BIGINT UNSIGNED` ; la clé étrangère H2e est alors impossible (erreur MySQL 3780) ;
- la migration aligne la colonne en `BIGINT UNSIGNED NULL DEFAULT NULL`, en conservant toutes les valeurs (NULL compris), et le vérifie après coup : type obtenu, puis **comparaison exacte, article par article**, de l'association « identifiant => valeur ou NULL » lue avant et après la modification ; la moindre différence interrompt la migration en citant les articles concernés ;
- elle ne fait **rien** sur une base déjà conforme (installation neuve notamment) ;
- elle **refuse sans rien modifier** toute structure inattendue : colonne absente, type non entier, NULL interdit, valeur par défaut non nulle, clé étrangère déjà posée, `type_articles.id` non conforme, ou valeurs négatives (jamais corrigées automatiquement) ;
- son retour arrière est volontairement sans effet (revenir au type signé recréerait le défaut) ;
- l'opération est écrite dans le journal Laravel (`storage/logs`).

H2e contrôle elle-même les types des trois clés **avant toute modification** : une incompatibilité l'interrompt sans qu'aucune clé ait été touchée.

### Étapes

1. **Identifier le moteur et sa version** (compte de migration) :

   ```sql
   SELECT VERSION(), @@log_bin, @@log_bin_trust_function_creators;
   ```

   Minimum : MySQL 5.7.2 ou MariaDB 10.2.3 (plusieurs déclencheurs sur le même événement). Versions testées : MariaDB 10.11 et MySQL 8.0.

2. **Vérifier les privilèges du compte de migration** :

   ```sql
   SHOW GRANTS FOR CURRENT_USER();
   ```

   Il faut, sur la base de GESTOK : les droits habituels des migrations (`CREATE`, `ALTER`, `DROP`, `INDEX`, `REFERENCES`, `SELECT`, `INSERT`, `UPDATE`, `DELETE`) et **`TRIGGER`**.

3. **Vérifier la journalisation binaire.** Si `@@log_bin = 1` et `@@log_bin_trust_function_creators = 0` (cas par défaut de MySQL 8), le compte doit aussi disposer de **`SUPER`** (MySQL) ou du privilège équivalent selon la version de MariaDB ; à défaut, l'administrateur de la base positionne `log_bin_trust_function_creators = 1` **le temps de la migration**, puis le rétablit. Sans l'une de ces conditions, la migration H2e échoue (c'est voulu).

   **Compte propriétaire.** Les déclencheurs s'exécutent avec les droits du compte qui les a créés (`DEFINER`). Utiliser un **compte technique de déploiement durable**, jamais un compte personnel : si ce compte est supprimé, les écritures sur les tables protégées échouent.

4. **Sauvegarder** la base (déclencheurs compris) et vérifier le fichier :

   ```bash
   mysqldump --single-transaction --routines --triggers <base> > sauvegarde_AAAAMMJJ.sql
   ```

   La sauvegarde contient la clause `DEFINER` : une restauration sur un autre serveur exige que ce compte y existe.

5. **Contrôler les références orphelines** (lecture seule ; base déjà initialisée). Les trois requêtes doivent renvoyer 0 ligne :

   ```sql
   SELECT m.id FROM mouvement_stocks m LEFT JOIN articles a ON a.id = m.article_id WHERE a.id IS NULL;
   SELECT x.id FROM articles x LEFT JOIN categories c ON c.id = x.categorie_id WHERE c.id IS NULL;
   SELECT x.id FROM articles x LEFT JOIN type_articles t ON t.id = x.type_article_id WHERE x.type_article_id IS NOT NULL AND t.id IS NULL;
   ```

   GESTOK ne les corrige jamais automatiquement : la migration s'arrête et les liste. Elles se traitent par décision de l'exploitant, après analyse. Sur une base neuve, ces contrôles réussissent naturellement.

5 bis. **Contrôler les types des colonnes liées** (lecture seule). Chaque colonne doit avoir le même type et le même signe que la clé primaire qu'elle référence (`bigint unsigned` partout) :

   ```sql
   SELECT TABLE_NAME, COLUMN_NAME, COLUMN_TYPE, IS_NULLABLE, COLUMN_DEFAULT
   FROM information_schema.COLUMNS
   WHERE TABLE_SCHEMA = DATABASE()
     AND ((TABLE_NAME = 'articles' AND COLUMN_NAME IN ('id', 'categorie_id', 'type_article_id'))
       OR (TABLE_NAME IN ('categories', 'type_articles') AND COLUMN_NAME = 'id')
       OR (TABLE_NAME = 'mouvement_stocks' AND COLUMN_NAME = 'article_id'))
   ORDER BY TABLE_NAME, COLUMN_NAME;
   SELECT COUNT(*) AS articles, COUNT(type_article_id) AS renseignees, MIN(type_article_id) AS minimum,
          MAX(type_article_id) AS maximum, SUM(type_article_id) AS somme, SUM(type_article_id < 0) AS negatives
   FROM articles;
   ```

   Si `articles.type_article_id` est en `bigint` sans `unsigned`, la migration d'alignement la corrigera ; noter le résultat de la seconde requête pour le comparer après l'alignement. Tout autre écart (type, NULL interdit, valeurs négatives) se traite par analyse avant de continuer.

6. **Exécuter les migrations** (après autorisation) :

   ```bash
   php artisan migrate --force
   ```

   (`--force` est exigé quand `APP_ENV=production`.)

7. **Vérifier les protections (obligatoire)** :

   ```bash
   php artisan gestok:verifier-protections-base
   ```

   Elle contrôle le moteur et sa version, la présence, la table, le moment, l'événement et le **contenu exact** de chaque déclencheur obligatoire, leur propriétaire, et la règle `RESTRICT` (ou `NO ACTION`) des trois clés. Code 0 uniquement si tout est conforme. `php artisan gestok:verifier-prerequis` intègre le même contrôle.

8. **Vérifier le propriétaire des déclencheurs** : la commande l'affiche pour chaque déclencheur (« propriétaire … ») ; ce doit être le compte technique durable. Contrôle direct :

   ```sql
   SELECT TRIGGER_NAME, DEFINER FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA = DATABASE();
   ```

9. **Contrôle fonctionnel**, sur la préproduction de préférence : une réception de commande, une livraison, une mise au rebut et une validation d'inventaire aboutissent ; les états de stock se génèrent.

10. **En cas d'échec** :
    - la migration H2e n'est pas enregistrée ; lire le message (condition manquante), corriger la condition (privilège, journalisation binaire, données orphelines), puis relancer `php artisan migrate --force` : la migration est rejouable ;
    - si la vérification échoue après une migration réussie : ne pas remettre l'application en service ; analyser la ligne `[ANOMALIE]` ;
    - retour arrière de la seule migration H2e, si décidé (il supprime les deux déclencheurs H2e, conserve les déclencheurs historiques et remet les trois clés en `CASCADE`), ou restauration de la sauvegarde. Procédure, dans cet ordre :
      1. exécuter `php artisan migrate:status` ;
      2. vérifier que la migration `2026_12_18_000001_proteger_les_mouvements_de_stock_en_base` est bien indiquée comme **Ran** ;
      3. uniquement si elle est bien enregistrée, exécuter :

         ```bash
         php artisan migrate:rollback --path=database/migrations/2026_12_18_000001_proteger_les_mouvements_de_stock_en_base.php
         ```

         L'option `--path` limite le retour arrière à ce seul fichier : toute autre migration est ignorée.

    > **Avertissement :** ne **jamais** exécuter cette procédure de retour arrière si la migration H2e a échoué ou n'a pas été enregistrée dans la table des migrations (`migrate:status` ne l'indique pas comme **Ran**). Dans ce cas, ne lancer **aucun** retour arrière, ni général ni ciblé : un retour arrière général annulerait le dernier **lot** enregistré, par exemple `2026_12_17_000003`, qui supprime les rôles ControleurStock et ValidateurInventaire et leurs permissions, ou `2026_12_19_000001` (jours fériés), qui supprime les tables des jours fériés et leur contenu. Diagnostiquer l'état de la base (`php artisan gestok:verifier-protections-base`, messages de la migration), puis suivre la reprise décrite au premier point : corriger la condition manquante et relancer la migration.

### Reprise après un échec partiel de H2e (erreur MySQL 3780)

Cas constaté sur une base installée avant le 31/07/2026, avec une version de H2e antérieure au contrôle préalable des types : `articles.type_article_id` en `BIGINT` signé ; la migration H2e a échoué sur la troisième clé (erreur 3780), après avoir déjà passé `mouvement_stocks.article_id` et `articles.categorie_id` en `RESTRICT` (sous MySQL, chaque `ALTER TABLE` est validé immédiatement). La clé vers `type_articles` est absente, les déclencheurs H2e aussi ; seuls les deux déclencheurs historiques sont présents ; H2e est **Pending**.

Cet état n'est pas dangereux pour les données (les cascades sont supprimées, les gardes applicatives restent actives), mais il est **non conforme** : toute exécution de `php artisan migrate` rejouerait H2e et échouerait de nouveau, bloquant les migrations suivantes.

**Interdits :** aucun `migrate:rollback` (ni général, ni ciblé : H2e n'est pas enregistrée), aucun `migrate:fresh` ou `migrate:refresh`, aucun `ALTER TABLE`, `DROP TRIGGER` ou `CREATE TRIGGER` manuel. Toutes les modifications passent par les deux migrations ; elles restent ainsi tracées dans la table `migrations`.

**Reprise**, après autorisation, application en maintenance :

1. **Contrôles préalables** (lecture seule) : étapes 1 à 3 et 5 bis ci-dessus, exécutées **par la connexion de Laravel** pour vérifier le compte réellement utilisé :

   ```bash
   php artisan tinker --execute="print_r(DB::selectOne('SELECT CURRENT_USER() u, DATABASE() d, VERSION() v, @@log_bin b, @@log_bin_trust_function_creators t')); foreach (DB::select('SHOW GRANTS') as \$g) echo implode('', (array) \$g), PHP_EOL;"
   ```

   puis `php artisan gestok:verifier-protections-base`. Résultat attendu : déclencheurs historiques `[OK]`, déclencheurs H2e `ABSENT`, clé `articles.type_article_id` « ABSENTE ; types incompatibles », deux autres clés conformes. Un déclencheur historique non conforme sera recréé par H2e (avec le compte de migration pour propriétaire). Contrôler aussi `php artisan migrate:status` : seules la migration d'alignement et H2e doivent être en attente.
2. `php artisan down`, puis **sauvegarde** (étape 4) et vérification du fichier (dernière ligne « Dump completed », présence des deux `CREATE … TRIGGER`).
3. **Alignement seul** :

   ```bash
   php artisan migrate --path=database/migrations/2026_12_17_000004_aligner_le_type_de_articles_type_article_id.php --force
   ```

   Vérifier : `articles.type_article_id` en `bigint unsigned`, NULL autorisé ; la seconde requête de l'étape 5 bis donne exactement les mêmes nombres et la même somme qu'avant ; `migrate:status` indique l'alignement **Ran** et H2e **Pending**.
4. **H2e seule** (si nécessaire, condition de journalisation binaire de l'étape 3 réunie juste avant) :

   ```bash
   php artisan migrate --path=database/migrations/2026_12_18_000001_proteger_les_mouvements_de_stock_en_base.php --force
   ```

   Les deux clés déjà en `RESTRICT` ne sont pas retouchées ; la troisième est posée ; les déclencheurs historiques conformes sont conservés ; les deux déclencheurs H2e sont créés.
5. **Vérifications** : `php artisan gestok:verifier-protections-base` et `php artisan gestok:verifier-prerequis` renvoient le code 0 ; quatre déclencheurs et trois clés `RESTRICT` (étape 8) ; rétablir `log_bin_trust_function_creators` s'il a été modifié.
6. `php artisan up`, puis contrôle en consultation (articles, stock, demandes, états, jours fériés).

Exécuter les deux migrations **séparément** leur donne deux lots distincts : un éventuel retour arrière de H2e (procédure ci-dessus, H2e **Ran** et seule dans le dernier lot) ne toucherait pas l'alignement. En cas d'échec à l'étape 3 ou 4 : aucune modification partielle (alignement atomique, contrôle des types avant toute clé), lire le message, corriger la condition, relancer la même commande. La restauration de la sauvegarde reste le dernier recours. Une répétition préalable sur une copie restaurée de la base est recommandée.

**Limites connues** : `TRUNCATE` et les cascades SQL n'exécutent pas les déclencheurs ; `article_commande.article_id` et `article_demande.article_id` restent en `CASCADE`, `mouvement_stocks.user_id` en `SET NULL` (un compte porteur de mouvements n'est jamais supprimé : règle applicative).

## 5. Mettre à jour les rôles et permissions

```bash
php artisan db:seed --class=RolesAndPermissionsSeeder
```

```bash
php artisan permission:cache-reset
```

Le seeder est idempotent. Il crée les nouvelles permissions, par exemple `corriger-cout-stock-initial`, réservée au SuperAdmin. Sans lui, les corrections exceptionnelles restent indisponibles. Sans la remise à zéro du cache, les permissions peuvent rester en mémoire jusqu'à 24 h.

**Module Inventaire.** Les rôles `ControleurStock` et `ValidateurInventaire` sont créés par la migration `2026_12_17_000003`, puis confirmés par le seeder. Leurs permissions sont `gerer-inventaires` et `valider-inventaires`.
- Aucun utilisateur ne les reçoit automatiquement, pas même le SuperAdmin.
- Un Admin ou un SuperAdmin les attribue explicitement dans la fiche utilisateur.
- Il faut au moins un contrôleur et un validateur **distincts** : personne ne valide un inventaire auquel il a participé.

Voir `docs/INVENTAIRE_GUIDE_FONCTIONNEL_ET_TECHNIQUE.md`.

## 6. Nettoyer les caches

```bash
php artisan optimize:clear
```

Cette commande vide les caches de configuration, de routes, de vues et d'événements. Un cache de routes ancien provoque par exemple l'erreur `Route [articles.cout_stock_initial.corriger] not defined` sur la fiche article. Si les caches sont utilisés en production, les régénérer ensuite : `php artisan config:cache` et `php artisan route:cache`. Redémarrer PHP-FPM ou le serveur web si OPcache est configuré sans revalidation des fichiers.

## 7. Contrôles de données (lecture seule)

```bash
php artisan gestok:verifier-prerequis
```

```bash
php artisan gestok:verifier-protections-base
```

Les deux commandes doivent renvoyer le code 0 (protections en base : § 4 bis).

```bash
php artisan gestok:stock:couts-initiaux --csv=couts_initiaux.csv
```

```bash
php artisan gestok:stock:stocks-initiaux-negatifs --csv=stocks_initiaux_negatifs.csv
```

```bash
php artisan gestok:stock:diagnostic-coherence --csv=diagnostic_coherence.csv --mouvements-csv=mouvements_signales.csv
```

- **Cohérence du stock (H2a)** : écarts entre le stock disponible et le registre, stocks négatifs, mouvements sans date ou futurs, ajustements. La commande est strictement en lecture seule. Mode d'emploi sur une copie de production, avec un compte en lecture seule : `docs/RAPPORT_H2A_DIAGNOSTIC_COHERENCE.md`.

- **Coûts initiaux à régulariser** : articles dont le coût historique du stock initial n'est pas déterminable. Régularisation tracée par un SuperAdmin, à l'écran (fiche article) ou par commande (`--article --cout --motif --par --confirmer`).
- **Stocks initiaux négatifs** : leur saisie est désormais interdite. Les valeurs existantes ne sont ni supprimées ni modifiées automatiquement. Elles sont valorisées « non déterminable » et signalées dans les états. Régularisation tracée par un SuperAdmin, à l'écran (fiche article) ou par commande (`--article --stock --motif --par --confirmer`). Sans `--confirmer`, la commande ne fait que simuler.

## 8. Vérification fonctionnelle

Générer au moins un état de stock (stock final) et un état des demandes (par agence), en PDF et en Excel. En cas de message « erreur technique », lire la dernière erreur de `storage/logs/laravel.log` : elle donne la cause exacte.

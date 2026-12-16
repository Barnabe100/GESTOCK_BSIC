# GESTOK — Procédure après récupération d'une nouvelle version

À suivre après chaque `git pull` (ou déploiement d'une nouvelle version), **dans l'ordre**.

> **Production :** aucune migration, aucun seeder et aucune régularisation ne doivent être lancés en production sans **autorisation explicite** et sans **sauvegarde préalable vérifiée**. Les commandes de contrôle (étapes 1, 2 et 7) sont en lecture seule.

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

## 4. Sauvegarder, puis appliquer les migrations (après validation)

1. Sauvegarder la base, par exemple : `mysqldump --single-transaction --routines --triggers <base> > sauvegarde_AAAAMMJJ.sql`. Vérifier que le fichier est complet.
2. Valider l'environnement : bonne base dans `.env`, étape 1 conforme.
3. Appliquer :

   ```bash
   php artisan migrate
   ```

   Les migrations de GESTOK sont additives ; aucune ne supprime de données.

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

# GESTOK : installation et gestion des mots de passe initiaux

Ce document décrit les deux secrets de mot de passe de GESTOK. **Il ne contient et ne doit jamais contenir de valeur réelle.**

## 1. Deux variables, deux fonctions, deux secrets distincts

| Variable (`.env` du serveur) | Fonction | Comptes concernés | Obligatoire |
|---|---|---|---|
| `GESTOK_MOT_DE_PASSE_INITIAL` | Mot de passe **provisoire** des comptes créés par **import** de fichier, et nouveau mot de passe attribué par la commande de rotation `gestok:mots-de-passe-exposes --appliquer` | Comptes importés (rôles du fichier) ; comptes renouvelés par la rotation | Seulement pour **importer** et pour **appliquer la rotation** |
| `GESTOK_SEED_MOT_DE_PASSE` | Mot de passe des **comptes d'installation**, créés par `php artisan db:seed` (`UserSeeder`) | `superadmin@test.com` (SuperAdmin et Demandeur), `admin@test.com` (Admin et Demandeur) | Seulement pour **`db:seed`** |

Principes :
- **Aucune valeur par défaut** dans le code, et jamais l'une utilisée à la place de l'autre.
- Chaque compte reçoit sa propre empreinte (hachage avec sel) et doit **changer son mot de passe à la première connexion**.
- L'application démarre normalement même si ces variables sont vides. Elles ne sont contrôlées qu'au moment de l'import, de la rotation ou du seeder.

## 2. Contrôles appliqués

Les contrôles ont lieu au moment de l'usage (classe `App\Comptes\SecretsInitiaux`) :

| Contrôle | Effet en cas d'échec |
|---|---|
| Variable absente ou vide | Import annulé avant toute création ; rotation refusée ; seeder arrêté avant toute création |
| Robustesse : au moins **12 caractères**, une majuscule, une minuscule, un chiffre, un caractère spécial, aucun mot prévisible (`password`, `gestok`, `bsic`, `azerty`, `admin`, `123456`…) | Même refus |
| Les deux variables renseignées avec la **même valeur** | Même refus : deux secrets distincts sont exigés |

Les messages d'erreur nomment la variable et la règle non respectée, **jamais la valeur**. Les valeurs n'apparaissent ni dans les journaux, ni dans les réponses HTTP, ni dans les messages.

## 3. Générer deux secrets distincts

Générez chaque secret séparément sur le serveur, par exemple :

```bash
php -r 'echo "Gk".bin2hex(random_bytes(9))."#A9z\n";'
```

Lancez la commande deux fois, une pour chaque variable. Contrôlez visuellement que les deux valeurs diffèrent. Ne copiez jamais ces valeurs dans un ticket, un courriel ou un document versionné.

## 4. Emplacement : le fichier `.env` local du serveur

- Renseignez les valeurs **uniquement** dans le fichier `.env` du serveur (ou dans le coffre de secrets de l'hébergement).
- Le fichier `.env.example`, versionné, garde les variables **vides** :
  ```
  GESTOK_MOT_DE_PASSE_INITIAL=
  GESTOK_SEED_MOT_DE_PASSE=
  ```
- **Git :** le `.env` est ignoré (`.gitignore`). Ne le forcez jamais dans un commit. N'inscrivez aucun mot de passe en clair dans le code, les seeders, les commandes, les tests (valeurs fictives seulement) ni la documentation.
- Droits du fichier : lisible par le seul compte du service web, par exemple `chmod 640 .env`, propriétaire le compte de déploiement, groupe celui du serveur web.

## 5. Cache de configuration (`php artisan config:cache`)

- `config:cache` écrit **toutes** les valeurs de configuration, secrets compris, **en clair** dans `bootstrap/cache/config.php`. Laravel **ne chiffre pas** ce fichier.
- **Protection :**
  - `bootstrap/cache` hors de la racine web publique (c'est le cas : seul `public/` est servi) ;
  - fichier lisible par le seul compte du service (`chmod 640`) ;
  - jamais inclus dans une sauvegarde partagée ni dans Git (déjà ignoré).
- **Après tout changement de secret,** régénérez le cache (`php artisan config:cache`), sinon l'ancienne valeur reste utilisée. Lancez `php artisan config:clear` si le cache n'est pas utilisé.
- **Journaux :** GESTOK n'y écrit jamais ces valeurs. En production, gardez `APP_DEBUG=false` pour qu'aucune page d'erreur n'affiche la configuration.

## 6. Installation neuve

1. Configurer la base, puis `php artisan migrate` avec un compte disposant des privilèges requis par les protections en base (H2e) : `TRIGGER`, et, si la journalisation binaire est active, `SUPER` ou l'accord de l'administrateur pour `log_bin_trust_function_creators = 1` le temps de la migration. Vérifier ensuite `php artisan gestok:verifier-protections-base` (code 0 obligatoire). Voir `docs/PROCEDURE_MISE_A_JOUR_GESTOK.md`, § 4 bis.
2. Générer **deux** secrets distincts (§ 3). Renseigner `GESTOK_SEED_MOT_DE_PASSE` (et `GESTOK_MOT_DE_PASSE_INITIAL` si des imports sont prévus).
3. Lancer `php artisan db:seed`. En production, Laravel exige une confirmation explicite ou l'option `--force` : ne l'utiliser qu'avec une autorisation.
4. Se connecter aux deux comptes d'installation et changer leur mot de passe (imposé).
5. **Vider** `GESTOK_SEED_MOT_DE_PASSE` dans `.env`, puis `php artisan config:cache` si le cache est utilisé.
6. Recommandé : créer des comptes nominatifs pour les administrateurs, puis désactiver les comptes `@test.com`.

## 7. Installation existante

- **Ne pas relancer `db:seed`** sans nécessité. S'il est relancé, il ne crée que les comptes d'installation **manquants**. Il ne modifie jamais un compte existant : mot de passe, rôles, désactivation et blocage restent inchangés. Il ne crée aucun doublon.
- Vérifier que `GESTOK_SEED_MOT_DE_PASSE` est vide.
- Vérifier que `GESTOK_MOT_DE_PASSE_INITIAL` respecte les règles du § 2, sinon les imports seront refusés avec un message explicite.

## 8. Rotation

- **`GESTOK_MOT_DE_PASSE_INITIAL` :** le changer après chaque campagne d'import (ou le vider entre deux campagnes), puis régénérer le cache de configuration. Les comptes déjà créés ne sont pas touchés : ils changent leur mot de passe à la première connexion.
- **Comptes utilisant encore un mot de passe connu ou exposé :** `php artisan gestok:mots-de-passe-exposes` (simulation par défaut), puis `--appliquer` après confirmation. Ces comptes reçoivent le mot de passe initial configuré, avec changement obligatoire.
- **`GESTOK_SEED_MOT_DE_PASSE` :** à vider après l'installation, et à régénérer seulement pour une nouvelle installation.

## 9. Comptes privilégiés

- Les comptes `superadmin@test.com` et `admin@test.com` ont des adresses connues : changer leur mot de passe dès la première connexion, et préférer des comptes nominatifs.
- Désactiver plutôt que supprimer : l'historique est conservé.
- Ne jamais partager le secret d'installation. Il ne sert qu'une fois.

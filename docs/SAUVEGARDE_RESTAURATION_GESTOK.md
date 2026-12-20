# GESTOK — Module de sauvegarde et de restauration

Document de référence : architecture, installation, configuration, exploitation et limites du module.
Documents associés :

- [`SECURITE_CLES_CHIFFREMENT_GESTOK.md`](SECURITE_CLES_CHIFFREMENT_GESTOK.md) : chiffrement, clé, conséquences d'une perte de clé ;
- [`PROCEDURES_RESTAURATION_INCIDENTS_GESTOK.md`](PROCEDURES_RESTAURATION_INCIDENTS_GESTOK.md) : restauration pas à pas, incidents, basculement manuel, reprise après perte du serveur ;
- [`RAPPORT_MODULE_SAUVEGARDE_RESTAURATION.md`](RAPPORT_MODULE_SAUVEGARDE_RESTAURATION.md) : rapport de réalisation et de tests.

> **Rien dans ce module n'a été exécuté sur la base de production `ges_stock`.** Le moteur et la version du serveur de production ne sont pas connus : les prérequis ci-dessous doivent être vérifiés par l'administrateur sur le serveur réel, puis validés par une restauration d'essai avant toute mise en service.

---

## 1. Principes

| Principe | Mise en œuvre |
|---|---|
| Sauvegarde complète et cohérente | Outil d'export du moteur (`mariadb-dump` / `mysqldump`) en `--single-transaction` (toutes les tables sont InnoDB ; une table d'un autre moteur fait échouer la sauvegarde). Déclencheurs, routines et événements inclus. |
| Jamais de SQL en clair sur le disque | Le flux de l'outil d'export est compressé (gzip) puis chiffré **en mémoire**, bloc par bloc, avant d'être écrit. La restauration déchiffre en mémoire et alimente directement le client SQL. |
| Chiffrement obligatoire et authentifié | libsodium, XChaCha20-Poly1305 en flux (*secretstream*) : toute modification, troncature ou ajout est détecté. Aucune option pour désactiver le chiffrement. |
| Fiabilité prouvée | Une sauvegarde n'est **exploitable** (statut « Vérifiée ») qu'après une vérification standard **et** une vérification complète réussies. |
| Restauration sans risque pour la base en service | Toujours dans une base **neuve** `gestok_restauration_…` (ou `gestok_essai_…`), jamais dans la base active ; compte technique dédié ; approbation par une personne distincte du demandeur. |
| Le web ne fait qu'enregistrer | Les opérations demandées dans l'interface sont mises en file ; le planificateur (processus technique) les exécute. Aucune route de téléchargement d'archive. |
| Traçabilité | Journal immuable `historique_sauvegardes`, visible dans l'onglet « Journal » du module et dans le journal d'audit (domaine « Sauvegardes et restaurations »). |

## 2. Architecture

### 2.1 Composants

| Élément | Rôle |
|---|---|
| `config/sauvegardes.php` | Configuration (variables d'environnement `GESTOK_SAUVEGARDE_*`, `GESTOK_RESTAURATION_*`). |
| `app/Sauvegardes/StockageSauvegardes` | Validation de l'emplacement, arborescence, espace disque, verrou. |
| `app/Sauvegardes/CleSauvegarde` | Lecture de la clé (fichier protégé), dérivation des sous-clés, identifiant public de clé. |
| `app/Sauvegardes/ArchiveChiffree` | Format d'archive : écriture (compression + chiffrement en flux) et lecture authentifiée. |
| `app/Sauvegardes/ManifesteSauvegarde` | Manifeste JSON signé (HMAC-SHA256) décrivant chaque archive. |
| `app/Sauvegardes/MoteurBase` | Détection du moteur, choix et contrôle de compatibilité des outils, fichiers d'identifiants temporaires. |
| `app/Sauvegardes/GestionnaireSauvegardes` | Création d'une sauvegarde (export, chiffrement, manifeste, vérifications). |
| `app/Sauvegardes/VerificationSauvegarde` | Vérifications standard et complète. |
| `app/Sauvegardes/RetentionSauvegardes` | Rétention, purge, protection, suppression manuelle. |
| `app/Sauvegardes/RestaurationBase` | Demandes, décision, exécution d'une restauration ou d'un essai. |
| `app/Sauvegardes/InventaireSauvegardes` | Reconstruction du catalogue à partir des manifestes. |
| `app/Sauvegardes/PlanificateurSauvegardes` | Passage du planificateur (file, politiques, purge, vérifications, restaurations approuvées, alertes). |
| `app/Sauvegardes/EtatSauvegardes` | État de santé (tableau de bord). |
| `app/Sauvegardes/AlertesSauvegardes` | Alertes : journal + notification des exploitants (une par jour et par type). |
| `app/Console/Commands/Sauvegardes/*` | Commandes Artisan `gestok:sauvegarde:*` et `gestok:restauration:*`. |
| `app/Http/Controllers/Sauvegardes/*`, `resources/views/sauvegardes/*` | Interface (menu « Sauvegardes »). |

### 2.2 Tables

| Table | Contenu |
|---|---|
| `sauvegarde_politiques` | Politiques automatiques : fréquence (quotidienne, hebdomadaire, mensuelle), heure, jours, conservation (quotidiennes, hebdomadaires, mensuelles, durée maximale). |
| `sauvegarde_parametres` | Réglages généraux (une ligne) : nombre minimal de sauvegardes vérifiées, conservation des manuelles, seuils d'alerte disque, dernier passage du planificateur. |
| `sauvegardes` | Catalogue : type, motif, statut, protection, taille, SHA-256, clé, moteur, outil, version de l'application, dates, erreur, suppression. |
| `sauvegarde_verifications` | Vérifications (niveau, résultat, détail des contrôles). |
| `restauration_demandes` | Demandes (base cible, motif, demandeur, approbateur, décision, reconstitution des déclencheurs). |
| `restaurations` | Exécutions (demande ou essai), base créée, conservée ou supprimée, rapport de contrôles. |
| `historique_sauvegardes` | Journal immuable de toutes les opérations. |

Le catalogue est dans la base de l'application ; **les manifestes sur disque font foi** : la commande `gestok:sauvegarde:inventorier` reconstruit le catalogue (par exemple sur un serveur réinstallé).

### 2.3 Stockage

```
<GESTOK_SAUVEGARDE_CHEMIN>/
├── archives/
│   ├── <ulid>.gsk                 archive chiffrée (0600)
│   └── <ulid>.manifeste.json      manifeste signé (0600)
├── .tmp/                          écriture en cours (chiffrée), renommage atomique à la fin
└── .verrou                        verrou : une seule opération à la fois
```

Format de l'archive `.gsk` : en-tête `GESTOKSV`, version, identifiant de clé (16 caractères), en-tête *secretstream* ; puis trames (longueur sur 4 octets + bloc chiffré de 1 Mio de flux gzip au plus) ; la dernière trame porte la marque de fin. Le manifeste contient notamment : identifiant, date, type, motif, politique, version et commit de l'application, base (nom, moteur, version), outil, taille et SHA-256 de l'archive, inventaire (lignes par table, déclencheurs et leur propriétaire, routines, événements) ; il est authentifié par HMAC-SHA256 (sous-clé dérivée de la clé de chiffrement).

## 3. Prérequis

### 3.1 PHP

- PHP 8.3 avec les extensions `sodium`, `zlib`, `pdo_mysql`, `posix` (déjà requises ou présentes en standard).
- `proc_open` autorisé pour la **ligne de commande** (planificateur et commandes) ; s'il est interdit dans le PHP du serveur web, le tableau de bord signale « Outil d'export » indisponible sans autre conséquence.
- Aucune dépendance Composer ajoutée.

### 3.2 Outils système

| Moteur du serveur | Outil d'export | Client d'import |
|---|---|---|
| MariaDB | `mariadb-dump` (ou `mysqldump` de MariaDB) | `mariadb` (ou `mysql` de MariaDB) |
| MySQL 8 | `mysqldump` 8.x | `mysql` 8.x |

Les outils doivent être de la **même famille** que le serveur et d'une version **au moins égale** (majeure) ; sinon la sauvegarde est refusée avec un message explicite. Ils sont détectés dans le `PATH` ou indiqués par `GESTOK_SAUVEGARDE_OUTIL_DUMP` et `GESTOK_SAUVEGARDE_OUTIL_CLIENT`.

### 3.3 Base de données

**Compte applicatif (export)** : le compte de l'application (`DB_USERNAME`) réalise l'export. Il lui faut `SELECT`, `SHOW VIEW`, `TRIGGER` (lecture des déclencheurs) sur la base ; `EVENT` et la lecture des routines seulement si la base en contient (ce n'est pas le cas aujourd'hui).

**Compte technique de restauration (obligatoire pour restaurer)**, distinct du compte applicatif (un compte identique est refusé). Exemple à adapter (l'administrateur choisit le mot de passe et l'hôte) :

```sql
CREATE USER 'gestok_restauration'@'localhost' IDENTIFIED BY '<mot de passe robuste>';
GRANT ALL PRIVILEGES ON `gestok\_restauration\_%`.* TO 'gestok_restauration'@'localhost';
GRANT ALL PRIVILEGES ON `gestok\_essai\_%`.*       TO 'gestok_restauration'@'localhost';
GRANT SELECT ON mysql.user TO 'gestok_restauration'@'localhost';
```

Ce compte ne peut agir **que** sur les bases préfixées : il ne peut ni lire ni modifier la base active.

Les déclencheurs de protection de GESTOK sont restaurés avec leur **propriétaire d'origine** (`DEFINER`). Pour cela le compte doit aussi pouvoir créer un objet au nom d'un autre compte :

| Moteur | Droit supplémentaire |
|---|---|
| MariaDB 10.5.2 et plus | `GRANT SET USER ON *.* TO …` (versions antérieures : `SUPER`) |
| MySQL 8.0 | `GRANT SET_USER_ID ON *.* TO …` (8.2 et plus : `SET_ANY_DEFINER`), et `GRANT SELECT ON mysql.global_grants TO …` |
| MySQL 8, propriétaire « compte système » (par exemple `root`) | en plus `GRANT SYSTEM_USER ON *.* TO …` |
| MySQL avec journalisation binaire active (`log_bin = 1`) et `log_bin_trust_function_creators = 0` | `SUPER`, **ou** l'administrateur positionne `log_bin_trust_function_creators = 1` le temps de la restauration |

Chacune de ces conditions est **contrôlée avant toute création de base** : en leur absence la restauration est refusée avec un message qui indique le droit manquant. Sans ces droits, l'option explicite « reconstituer les déclencheurs » (§ 7.4) reste possible. Recommandation : en production, faire porter les déclencheurs par le compte applicatif plutôt que par `root`.

Le compte de restauration est déclaré par `GESTOK_RESTAURATION_DB_USERNAME` et `GESTOK_RESTAURATION_DB_PASSWORD` ; l'hôte, le port et le socket reprennent ceux de l'application, sauf `GESTOK_RESTAURATION_DB_HOST`, `_PORT`, `_SOCKET`.

### 3.4 Planificateur (cron) — indispensable

Le module s'appuie sur le planificateur de Laravel. Sans lui, **aucune** sauvegarde automatique ni opération demandée dans l'interface n'est exécutée (le tableau de bord affiche alors « Planificateur inactif »). Installer, pour l'utilisateur qui exécute l'application (celui du serveur web, par exemple `www-data`) :

```bash
crontab -u www-data -e
```

et ajouter :

```
* * * * * cd /chemin/vers/gestok && php artisan schedule:run >> /dev/null 2>&1
```

La tâche `gestok:sauvegarde:planificateur` tourne chaque minute, sans chevauchement (`withoutOverlapping`). Le même utilisateur doit pouvoir lire la clé et écrire dans le stockage ; c'est aussi celui du serveur web, qui lit la clé pour le tableau de bord. Contrôle : `php artisan schedule:list`.

### 3.5 Configuration (`.env`)

| Variable | Obligatoire | Rôle |
|---|---|---|
| `GESTOK_SAUVEGARDE_CHEMIN` | oui | Répertoire absolu du stockage. **Aucune valeur par défaut.** |
| `GESTOK_SAUVEGARDE_CLE_FICHIER` | oui | Fichier de la clé (voir le document sur la sécurité). |
| `GESTOK_SAUVEGARDE_CLES_ANCIENNES` | non | Anciennes clés, pour relire d'anciennes archives après un changement de clé. |
| `GESTOK_SAUVEGARDE_OUTIL_DUMP`, `GESTOK_SAUVEGARDE_OUTIL_CLIENT` | non | Chemins des outils, si la détection automatique ne convient pas. |
| `GESTOK_RESTAURATION_DB_USERNAME`, `GESTOK_RESTAURATION_DB_PASSWORD` | pour restaurer | Compte technique dédié. |
| `GESTOK_RESTAURATION_DB_HOST`, `_PORT`, `_SOCKET` | non | Par défaut, ceux de l'application. |
| `GESTOK_SAUVEGARDE_DELAI` | non | Durée maximale d'un export ou d'un import (secondes, 21 600 par défaut). |
| `GESTOK_SAUVEGARDE_ALERTE_PLANIFICATEUR` | non | Minutes sans passage du planificateur avant alerte (10 par défaut). |
| `GESTOK_COMMIT` | non | Commit déployé, inscrit au manifeste si le répertoire `.git` est absent. |

Après modification : `php artisan config:clear` (ou `config:cache`).

## 4. Installation

1. Déployer le code, puis appliquer les migrations (après sauvegarde vérifiée de la base, selon [`PROCEDURE_MISE_A_JOUR_GESTOK.md`](PROCEDURE_MISE_A_JOUR_GESTOK.md)). Deux migrations : `2026_12_21_000001_creer_le_module_de_sauvegarde` (tables) et `2026_12_21_000002_creer_les_roles_de_sauvegarde` (rôles et permissions, attribués à personne).
2. Créer le répertoire de stockage, **hors** de l'application, du dépôt Git et de `public/` :
   ```bash
   sudo install -d -m 0700 -o www-data -g www-data /srv/gestok-sauvegardes
   ```
   Le module refuse : un chemin relatif, `/`, un répertoire inexistant, situé dans l'application ou dans `public/`, contenant l'application, situé dans un dépôt Git, accessible au groupe ou aux autres (droits autres que 0700), ou non accessible en écriture.
3. Créer la clé (voir le document sur la sécurité, § 3), en faire **immédiatement** une copie hors du serveur.
4. Renseigner le `.env` (§ 3.5), puis `php artisan config:clear`.
5. Créer le compte technique de restauration (§ 3.3).
6. Installer la tâche cron (§ 3.4).
7. Attribuer les rôles (menu Utilisateurs) : **ExploitantSauvegarde** à l'exploitant, **ApprobateurRestauration** à une autre personne. Aucun autre rôle, SuperAdmin compris, n'a accès au module.
8. Créer au moins une politique (menu Sauvegardes › Politiques et rétention).
9. Contrôler : tableau de bord sans alerte rouge ; `php artisan gestok:sauvegarde:creer --motif="Mise en service"` ; puis une restauration d'essai `php artisan gestok:restauration:essai <ulid> --appliquer`.

## 5. Rôles et droits

| Capacité | ExploitantSauvegarde | ApprobateurRestauration |
|---|:---:|:---:|
| Consulter (tableau de bord, historique, politiques, restaurations, journal) | ✔ | ✔ |
| Demander une sauvegarde manuelle, une vérification | ✔ | |
| Protéger / retirer la protection, supprimer (motif obligatoire) | ✔ | |
| Gérer les politiques et les réglages | ✔ | |
| Demander une restauration | ✔ | |
| Approuver ou refuser une restauration | | ✔ (jamais sa propre demande) |

Chaque capacité exige **le rôle et la permission** : une permission attribuée seule ne suffit pas, et le SuperAdmin n'a aucun accès implicite. Les commandes Artisan, réservées aux personnes ayant accès au serveur, ne passent pas par ces rôles : leur usage est tracé comme « Processus technique (utilisateur système) ».

## 6. Sauvegardes

### 6.1 Manuelle

- Interface : tableau de bord › « Sauvegarde manuelle » (motif facultatif, obligatoire si protégée). La demande est exécutée au passage suivant du planificateur (en général dans la minute).
- Ligne de commande : `php artisan gestok:sauvegarde:creer --motif="…" [--protegee]`.

### 6.2 Automatique

Une politique définit la fréquence (quotidienne ; hebdomadaire avec ses jours ; mensuelle avec un jour de 1 à 28) et l'heure (fuseau de l'application). Plusieurs politiques peuvent coexister. Une échéance manquée (serveur arrêté, cron absent) est rattrapée **une seule fois** au passage suivant. Après chaque sauvegarde automatique vérifiée, la purge (§ 8) est appliquée.

### 6.3 Déroulement

1. Contrôles : configuration, clé, stockage, nom de base, compatibilité de l'outil, tables InnoDB uniquement, espace disque (taille des données + seuil d'alerte).
2. Inventaire de la base dans un instantané cohérent (lignes par table, déclencheurs, routines, événements).
3. Export → compression → chiffrement → fichier temporaire ; contrôle du code de sortie et de la fin du dump (`-- Dump completed`).
4. `fsync`, renommage atomique, droits 0600, manifeste signé.
5. Vérification standard puis complète ; statut « Vérifiée » seulement si les deux réussissent.

Les identifiants de la base sont passés à l'outil par un fichier temporaire 0600 (supprimé aussitôt), jamais en ligne de commande. Une seule opération à la fois (verrou) ; un échec est enregistré, journalisé et signalé.

## 7. Vérification et restauration

### 7.1 Vérifications

| Niveau | Contrôles |
|---|---|
| Standard | Présence de l'archive et du manifeste ; authenticité du manifeste ; cohérence avec le catalogue ; taille ; SHA-256 ; en-tête et identifiant de clé. |
| Complète | Standard + déchiffrement authentifié de **toute** l'archive, décompression, fin du dump présente, nombre de tables égal au manifeste, déclencheurs obligatoires présents. |

Un échec d'intégrité passe la sauvegarde au statut « Corrompue » (alerte). Une clé absente ou une erreur de configuration fait échouer la vérification **sans** déclarer la sauvegarde corrompue. Vérification à la demande : interface (fiche de la sauvegarde) ou `php artisan gestok:sauvegarde:verifier <ulid> [--complete]`.

### 7.2 Restauration (circuit)

1. **Demande** (ExploitantSauvegarde) : sauvegarde vérifiée, nom de la base cible (`gestok_restauration_<nom>`, lettres minuscules, chiffres, `_`), motif.
2. **Décision** (ApprobateurRestauration, personne distincte) : approbation, ou refus motivé. Annulation possible tant que la demande n'est pas exécutée.
3. **Exécution** par le planificateur (ou `php artisan gestok:restauration:executer <ulid> --appliquer`) :
   - verrou, vérification standard de l'archive ;
   - contrôles préalables : préfixe exact, base cible ≠ base active, manifeste authentique, compte dédié, base cible **inexistante**, même famille de moteur et version cible ≥ source, client compatible, propriétaires des déclencheurs et droits (§ 3.3), espace disque ;
   - création de la base neuve (utf8mb4), import en flux (rien en clair sur le disque) ;
   - contrôles dans un **processus séparé connecté à la seule base restaurée** (§ 7.3) ;
   - rapport, statut « Réussie », « Réussie avec anomalies » ou « Échec », journal, alerte en cas d'anomalie. Une défaillance d'un déclencheur obligatoire (absent, non conforme ou inopérant) ou l'impossibilité d'exécuter les contrôles donne **toujours** « Échec » (« Base restaurée non conforme »), jamais « Réussie avec anomalies ».
4. La base restaurée est **conservée** ; l'application continue d'utiliser la base active. Le basculement est manuel (voir les procédures).

Simulation sans aucune écriture : `php artisan gestok:restauration:valider <ulid>` ou `gestok:restauration:executer <ulid>` sans `--appliquer`.

### 7.3 Contrôles de la base restaurée

- Protections en base (`ProtectionsBase::verifier()`) : déclencheurs présents, conformes, propriétaire ; clés étrangères en RESTRICT.
- **Fonctionnement réel** des déclencheurs : modification (`SET id = id`) et suppression d'un mouvement de stock tentées dans une transaction **toujours annulée**, après une nouvelle vérification que la connexion vise la base restaurée ; elles doivent être refusées par le déclencheur (`SQLSTATE 45000`). Une opération acceptée ou une autre erreur est une défaillance critique : restauration en échec. Sans aucun mouvement dans la base, le fonctionnement est noté « non vérifiable » (observation), jamais « conforme ».
- Commandes existantes : `gestok:verifier-prerequis`, `gestok:verifier-protections-base`, `gestok:stock:diagnostic-coherence` ; `gestok:continuite` est **informative** (elle décrit l'organisation de la source, reproduite fidèlement : ses alertes apparaissent en « Observations », pas en anomalies).
- Compteurs d'auto-incrément supérieurs aux identifiants.
- Nombre de lignes par table égal à l'inventaire du manifeste.

Le processus de contrôle refuse de s'exécuter si sa connexion n'est pas exactement la base restaurée attendue (protection contre une configuration en cache).

### 7.4 Propriétaire des déclencheurs (`DEFINER`)

Par défaut, si le propriétaire d'origine n'existe pas sur le serveur, ou si le compte de restauration n'a pas le droit de le reprendre, la restauration est **refusée avant toute création**. L'option explicite « Reconstituer les déclencheurs » (case de la demande, soumise à l'approbation ; option `--reconstituer-declencheurs` des commandes) importe les données **sans** les déclencheurs, puis les recrée avec `ProtectionsBase::installerDeclencheursObligatoires()` sous le compte de restauration, vérifie leur présence et leur fonctionnement, et journalise les propriétaires avant et après (`declencheurs_reconstitues`). Elle ne peut pas être ajoutée au moment de l'exécution si elle n'a pas été demandée et approuvée.

### 7.5 Restauration d'essai

`php artisan gestok:restauration:essai <ulid> --appliquer [--conserver] [--reconstituer-declencheurs]` restaure dans une base jetable `gestok_essai_<ulid>_<horodatage>`, exécute tous les contrôles, puis **supprime** la base. La suppression n'a lieu que si cette exécution a elle-même créé la base et l'a enregistrée (jamais sur la seule foi du préfixe), si le préfixe est exact, si ce n'est pas la base active et si la base n'a pas été conservée ; elle est journalisée (`base_essai_supprimee`). Avec `--conserver`, la base est gardée pour examen et ne sera jamais supprimée par le module. Recommandation : un essai au moins mensuel, et après chaque mise à jour de l'application ou du serveur.

## 8. Rétention

- Par politique : la plus récente sauvegarde vérifiée de chaque jour, de chaque semaine ISO et de chaque mois est conservée, dans la limite des nombres fixés ; au-delà de la durée maximale éventuelle, elle devient purgeable.
- Sauvegardes manuelles (et automatiques d'une politique supprimée) : purgeables après la durée de conservation des manuelles.
- **Jamais purgées** : les sauvegardes protégées, celles utilisées par une restauration en attente, approuvée ou en cours, et celles qui feraient passer le nombre de sauvegardes vérifiées sous le minimum (les plus anciennes partent en premier).
- Seules les sauvegardes « Vérifiées » sont purgées automatiquement ; les échecs et corrompues restent visibles (suppression manuelle motivée).
- `php artisan gestok:sauvegarde:purger` : **simulation** (liste et raisons) ; `--appliquer` : purge réelle, journalisée.
- Suppression manuelle (interface, motif obligatoire) : mêmes protections. L'entrée du catalogue est conservée (statut « Supprimée »).

## 9. Supervision et alertes

Le tableau de bord signale notamment : stockage invalide, clé illisible, outil incompatible, compte de restauration absent, planificateur inactif, aucune sauvegarde vérifiée, dernière sauvegarde en échec, sauvegardes corrompues ou archives absentes, minimum non atteint, politique en retard, aucune politique active, espace disque sous les seuils, restaurations à décider ; et en permanence l'avertissement « même disque ». Les alertes émises par le processus technique (échec de sauvegarde, sauvegarde corrompue, échec ou anomalies de restauration, espace disque, configuration) sont journalisées et notifiées aux titulaires du rôle ExploitantSauvegarde (une notification par jour et par type).

## 10. Commandes Artisan

| Commande | Effet |
|---|---|
| `gestok:sauvegarde:creer [--motif=] [--protegee]` | Sauvegarde manuelle immédiate. |
| `gestok:sauvegarde:lister [--toutes] [--limite=30]` | Catalogue. |
| `gestok:sauvegarde:verifier <ulid> [--complete]` | Vérification. |
| `gestok:sauvegarde:purger [--appliquer]` | Rétention (simulation par défaut). |
| `gestok:sauvegarde:inventorier [--appliquer]` | Reconstruction du catalogue depuis les manifestes (simulation par défaut). Les sauvegardes retrouvées sont ajoutées **protégées et à revérifier**. Code de sortie non nul si un manifeste est ignoré (non authentique, archive absente). |
| `gestok:sauvegarde:planificateur` | Passage du planificateur (lancé chaque minute par `schedule:run`). |
| `gestok:restauration:valider <ulid> [--reconstituer-declencheurs]` | Contrôles préalables, sans écriture. |
| `gestok:restauration:executer <ulid> [--appliquer] [--reconstituer-declencheurs]` | Exécution d'une demande **approuvée** (simulation par défaut). |
| `gestok:restauration:essai <ulid> [--appliquer] [--conserver] [--reconstituer-declencheurs]` | Restauration d'essai (simulation par défaut). |

Aucune commande ne permet de restaurer dans la base active ni dans une base existante.

## 11. Limites (version 1)

- **Même disque** : les sauvegardes ne protègent pas contre la perte du disque ou du serveur. La copie externe régulière (archives + manifestes) et la conservation séparée de la clé relèvent de l'administrateur.
- Pas de restauration dans la base active, pas de basculement automatique (procédure manuelle documentée).
- Pas de sauvegarde incrémentale ni de restauration à un instant précis (journal binaire) : la perte de données maximale correspond à l'intervalle entre deux sauvegardes.
- Restauration seulement vers la même famille de moteur (MariaDB → MariaDB, MySQL → MySQL), de version égale ou supérieure.
- Bases entièrement InnoDB (vérifié à chaque sauvegarde).
- Les fichiers déposés par l'application (s'il y en a dans `storage/`) et le fichier `.env` ne sont pas sauvegardés par le module.
- Une seule opération à la fois ; une sauvegarde longue retarde les opérations suivantes (elles attendent le passage suivant).
- Les contrôles d'existence et de droits du compte de restauration dépendent de droits de lecture sur `mysql.user` (et `mysql.global_grants` pour MySQL) ; sans eux, l'existence est notée « non vérifiable » et l'import lui-même fait foi.

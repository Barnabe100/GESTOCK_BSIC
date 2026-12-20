# GESTOK — Procédures : restauration, incidents, basculement, reprise

Procédures d'exploitation du module décrit dans [`SAUVEGARDE_RESTAURATION_GESTOK.md`](SAUVEGARDE_RESTAURATION_GESTOK.md). Les commandes sont lancées depuis le répertoire de l'application, sous l'utilisateur de l'application (par exemple `sudo -u www-data php artisan …`).

> Aucune de ces procédures n'a été exécutée en production. Une **répétition complète** sur un serveur de test (sauvegarde, restauration, contrôle, basculement fictif) est recommandée avant d'en avoir besoin.

---

## 1. Restaurer une sauvegarde (cas courant)

Objectif : obtenir, à côté de la base en service, une base `gestok_restauration_<nom>` identique à une sauvegarde, pour consultation, comparaison, récupération de données ou basculement.

1. **Choisir la sauvegarde** : menu Sauvegardes › Historique ; uniquement une sauvegarde « Vérifiée ». En cas de doute, demander une vérification complète et attendre le résultat.
2. **Demander** (ExploitantSauvegarde) : fiche de la sauvegarde › « Demander une restauration », ou menu Restaurations › « Demander une restauration ». Nom de la base : lettres minuscules, chiffres, `_` (exemple : `avant_cloture_2026`), motif précis. Cocher « Reconstituer les déclencheurs » **seulement** si un contrôle préalable l'a rendu nécessaire (§ 2.4).
3. **Approuver** (ApprobateurRestauration, une autre personne) : examiner la sauvegarde, la base cible et le motif ; approuver, ou refuser avec motif.
4. **Exécution** : automatique au passage suivant du planificateur. Pour la suivre ou l'exécuter immédiatement (administrateur du serveur) :
   ```bash
   php artisan gestok:restauration:valider <ulid-de-la-demande>
   ```
   ```bash
   php artisan gestok:restauration:executer <ulid-de-la-demande> --appliquer
   ```
5. **Lire le rapport** (fiche de la demande) : statut « Réussie » attendu. « Réussie avec anomalies » : lire chaque anomalie avant tout usage. « Échec » avec « Base restaurée non conforme » : un déclencheur obligatoire est absent ou inopérant, la base ne doit pas être utilisée (§ 2.2). « Observations » : état de la source reproduit fidèlement (par exemple les alertes de continuité), sans défaut de restauration.
6. La base restaurée reste en place ; la base en service est **inchangée**. Supprimer la base restaurée quand elle n'est plus utile relève de l'administrateur (`DROP DATABASE gestok_restauration_<nom>;`, après vérification du nom exact).

## 2. Incidents et alertes

| Alerte (tableau de bord) | Cause probable | Action |
|---|---|---|
| Planificateur inactif | Tâche cron absente, arrêtée, ou exécutée sous un autre utilisateur. | `crontab -u www-data -l` ; réinstaller la ligne `schedule:run` (référence § 3.4) ; vérifier `php artisan schedule:list`. |
| Stockage des sauvegardes | `GESTOK_SAUVEGARDE_CHEMIN` absent, droits ≠ 0700, répertoire supprimé ou déplacé dans l'application. | Corriger le répertoire (référence § 4), `php artisan config:clear`. |
| Clé de chiffrement | Fichier absent, droits ouverts, contenu altéré. | Voir [`SECURITE_CLES_CHIFFREMENT_GESTOK.md`](SECURITE_CLES_CHIFFREMENT_GESTOK.md) § 4. |
| Outil d'export | Outil absent, d'une autre famille que le serveur, ou plus ancien (après une mise à jour du serveur de base de données). | Installer le client correspondant au serveur ; au besoin renseigner `GESTOK_SAUVEGARDE_OUTIL_DUMP` / `_CLIENT`. |
| Dernière sauvegarde en échec | Voir le message d'erreur sur la fiche (espace disque, outil, droits, table non InnoDB, délai dépassé…). | Corriger la cause, puis lancer une sauvegarde manuelle. |
| Sauvegardes corrompues | Archive ou manifeste modifié, tronqué, disque défaillant. | Ne pas utiliser la sauvegarde ; contrôler le disque (`dmesg`, SMART) ; lancer une sauvegarde manuelle ; supprimer la sauvegarde corrompue avec motif une fois l'analyse faite. |
| Archives absentes | Fichiers déplacés ou supprimés hors de l'application. | Remettre les fichiers puis `php artisan gestok:sauvegarde:inventorier --appliquer` ; sinon, l'absence est constatée et tracée. |
| Nombre minimal non atteint | Échecs répétés, suppressions. | Lancer une sauvegarde manuelle ; examiner les échecs. |
| Politique en retard | Planificateur arrêté pendant l'échéance, ou opération longue en cours. | Vérifier le planificateur ; la sauvegarde est rattrapée une fois au passage suivant. |
| Espace disque insuffisant | Croissance de la base, rétention trop longue. | Libérer de l'espace, réduire la rétention (Politiques et rétention), `php artisan gestok:sauvegarde:purger` puis `--appliquer`. Sous le seuil en Mo, aucune sauvegarde n'est lancée. |
| Compte technique de restauration | Variables `GESTOK_RESTAURATION_DB_*` absentes, ou identiques au compte applicatif. | Créer le compte dédié (référence § 3.3). |

### 2.1 Une restauration échoue aux contrôles préalables

Le message indique le contrôle en cause ; **rien n'a été créé**. Corriger (droits du compte, espace, nom de base déjà utilisé…) puis faire une **nouvelle** demande (une demande en échec n'est pas rejouée).

### 2.2 Une restauration échoue pendant l'import ou aux contrôles

La base cible a été créée mais est incomplète : elle ne doit pas être utilisée. L'administrateur la supprime après vérification du nom exact. Corriger la cause indiquée (le plus souvent : droits sur le propriétaire des déclencheurs, journalisation binaire), puis nouvelle demande avec un autre nom.

### 2.3 « Réussie avec anomalies »

Ne pas utiliser la base pour un basculement tant que chaque anomalie n'est pas expliquée : nombre de lignes différent, compteur d'auto-incrément, diagnostic de cohérence du stock. (Un déclencheur obligatoire absent ou inopérant ne figure jamais ici : il met la restauration en échec.) Recommencer avec une sauvegarde plus ancienne si nécessaire.

### 2.4 Propriétaire des déclencheurs

- Message « n'existe pas sur le serveur cible » ou « n'a pas le droit… » : de préférence, accorder le droit au compte technique (référence § 3.3) et refaire la demande.
- Sinon : nouvelle demande avec « Reconstituer les déclencheurs » ; l'approbateur valide ce changement de propriétaire ; il est tracé (journal : « Déclencheurs reconstitués »).

### 2.5 Panne pendant une sauvegarde

Le fichier en cours reste dans `.tmp` (chiffré) et l'entrée du catalogue en « En cours » ou « Échec ». Le fichier temporaire est supprimé à la sauvegarde suivante. Aucune archive incomplète n'est jamais présentée comme exploitable.

## 3. Basculement manuel vers une base restaurée (hors application, V1)

À n'engager que sur **décision formelle** (perte ou corruption avérée de la base en service), après une restauration « Réussie » de la sauvegarde choisie. Procédure à réaliser par l'administrateur, application arrêtée :

1. `php artisan down` (maintenance).
2. **Sauvegarder la base en service telle quelle**, même endommagée : `php artisan gestok:sauvegarde:creer --motif="Avant basculement" --protegee` (si elle échoue, faire un export manuel de secours selon [`PROCEDURE_MISE_A_JOUR_GESTOK.md`](PROCEDURE_MISE_A_JOUR_GESTOK.md)).
3. Mesurer la perte : les opérations saisies **après** la sauvegarde restaurée ne figurent pas dans la base restaurée ; les recenser (pièces papier, journaux) pour ressaisie.
4. Accorder au **compte applicatif** les droits sur la base restaurée (mêmes droits que sur l'ancienne base) :
   ```sql
   GRANT SELECT, INSERT, UPDATE, DELETE, CREATE, ALTER, INDEX, DROP, REFERENCES, TRIGGER, CREATE TEMPORARY TABLES, LOCK TABLES
     ON `gestok_restauration_<nom>`.* TO '<compte applicatif>'@'<hôte>';
   ```
   (adapter à la liste réelle des droits du compte : `SHOW GRANTS FOR '<compte applicatif>'@'<hôte>';`).
5. Modifier `DB_DATABASE` dans le `.env` : `gestok_restauration_<nom>` ; `php artisan config:clear` (ou `config:cache`).
6. Contrôles :
   ```bash
   php artisan gestok:verifier-prerequis
   ```
   ```bash
   php artisan gestok:verifier-protections-base
   ```
   ```bash
   php artisan gestok:stock:diagnostic-coherence
   ```
   ```bash
   php artisan migrate:status
   ```
7. `php artisan up`, contrôle fonctionnel par un utilisateur de référence, information des utilisateurs, ressaisie des opérations perdues.
8. Conserver l'ancienne base **sans la supprimer** jusqu'à décision écrite. Les sauvegardes suivantes porteront sur la nouvelle base (le nom figure au manifeste).

Le nom `gestok_restauration_<nom>` peut être conservé durablement. Pour revenir à un nom habituel, l'administrateur peut restaurer à nouveau vers une base de son choix par les outils du serveur ; ce renommage est hors du module.

## 4. Reprise après perte du serveur

Condition : disposer **hors du serveur perdu** (a) d'une copie des archives et manifestes, (b) de la clé (copie séparée), (c) du code de l'application dans la même version ou plus récente. Sans la clé, la reprise est impossible.

1. Installer le nouveau serveur : PHP, serveur de base de données de **même famille** et de version égale ou supérieure, outils client correspondants ; déployer l'application ([`DEPLOIEMENT_FINALISATION_2026.md`](DEPLOIEMENT_FINALISATION_2026.md)).
2. Créer une base applicative **provisoire** vide, renseigner le `.env`, `php artisan migrate`, puis le seeder des rôles (`php artisan db:seed --class=RolesAndPermissionsSeeder`). Cette base ne sert qu'à faire fonctionner le module le temps de la reprise.
3. Recréer le stockage (0700) et y copier les archives et manifestes dans `archives/` (droits 0600) ; replacer la clé (0600) ; renseigner `GESTOK_SAUVEGARDE_*` ; créer le compte technique de restauration (`GESTOK_RESTAURATION_*`).
4. Reconstituer le catalogue :
   ```bash
   php artisan gestok:sauvegarde:inventorier
   ```
   ```bash
   php artisan gestok:sauvegarde:inventorier --appliquer
   ```
5. Vérifier complètement la sauvegarde choisie (les sauvegardes inventoriées sont protégées et à revérifier) :
   ```bash
   php artisan gestok:sauvegarde:verifier <ulid> --complete
   ```
6. Restaurer dans une base conservée (sur un serveur reconstruit, aucun approbateur n'existe encore : l'administrateur utilise l'essai conservé, tracé comme processus technique) :
   ```bash
   php artisan gestok:restauration:essai <ulid> --appliquer --conserver
   ```
   Si le propriétaire d'origine des déclencheurs n'existe pas sur le nouveau serveur : le recréer avec les mêmes droits que sur l'ancien serveur, ou ajouter `--reconstituer-declencheurs` (tracé).
7. Lire le rapport (statut « Réussie » attendu), puis basculer (§ 3, étapes 4 à 8) vers la base `gestok_essai_…` conservée.
8. Une fois en service : supprimer la base provisoire, installer la tâche cron, contrôler le tableau de bord, lancer une sauvegarde manuelle et une restauration d'essai, et refaire immédiatement une copie externe.

## 5. Copie externe (recommandée, à la charge de l'administrateur)

Le module ne copie rien hors du serveur. Recommandation : au moins une fois par semaine et après chaque sauvegarde importante, copier `archives/` (fichiers `.gsk` et `.manifeste.json`) vers un support externe ou un autre serveur, par exemple avec `rsync -a` sous un compte dédié ; conserver la clé **ailleurs**. Les archives étant chiffrées et authentifiées, leur copie ne divulgue pas les données sans la clé, et toute altération pendant le transport est détectée à la vérification.

## 6. Contrôles périodiques recommandés

| Fréquence | Contrôle |
|---|---|
| Chaque jour ouvré | Tableau de bord sans alerte rouge. |
| Chaque semaine | Copie externe ; lecture du journal (échecs, suppressions, purges). |
| Chaque mois | Restauration d'essai d'une sauvegarde récente : `php artisan gestok:restauration:essai <ulid> --appliquer`. |
| Après une mise à jour de l'application, du serveur de base de données ou des outils | Sauvegarde manuelle puis restauration d'essai. |
| Chaque année | Répétition complète de la reprise après perte du serveur (§ 4) sur un serveur de test ; contrôle de la copie de la clé. |

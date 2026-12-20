# GESTOK — Chiffrement des sauvegardes et clé

Le chiffrement des sauvegardes est **obligatoire** et ne peut pas être désactivé. Conformément à la décision du 20/12/2026, il n'y a pas de module ni de processus fonctionnel de gestion des clés : un mécanisme technique unique, simple et éprouvé, configuré par l'administrateur du serveur.

## 1. Mécanisme retenu

| Élément | Choix | Raison |
|---|---|---|
| Bibliothèque | libsodium (extension PHP `sodium`, intégrée à PHP depuis 7.2) | Aucune dépendance ajoutée ; bibliothèque de référence, sans paramètre dangereux à régler. |
| Chiffrement | XChaCha20-Poly1305 en flux (`crypto_secretstream`) | Chiffrement **authentifié** : la moindre modification, la troncature, l'ajout de données ou l'inversion de blocs sont détectés au déchiffrement. Nonce aléatoire de 192 bits par archive : pas de risque de réutilisation. Traitement par blocs de 1 Mio : mémoire constante, quelle que soit la taille de la base. |
| Compression | gzip, **avant** chiffrement, en flux | Le SQL n'existe jamais en clair sur le disque, même temporairement. |
| Manifeste | HMAC-SHA256 sur le JSON canonique | Le manifeste (taille, empreinte, inventaire) ne peut pas être modifié sans la clé. |
| Sous-clés | `crypto_kdf_derive_from_key` (contextes distincts pour le chiffrement et le manifeste) | Une même clé maîtresse, deux usages séparés. |
| Empreinte | SHA-256 de l'archive (catalogue et manifeste) | Contrôle rapide de l'intégrité du fichier. |
| Identifiant de clé | 16 caractères hexadécimaux dérivés de la clé (HMAC), inscrits dans l'archive | Permet de savoir quelle clé ouvre une archive, sans rien révéler de la clé. |

La clé n'apparaît jamais dans les journaux, les messages d'erreur, le catalogue, les manifestes, l'interface ni les traces de débogage (`__debugInfo` masqué, sérialisation interdite).

## 2. Prérequis techniques

- Extension PHP `sodium` (vérifier : `php -m | grep sodium`).
- Un fichier de clé lisible **uniquement** par l'utilisateur qui exécute l'application (serveur web et cron) : propriétaire cet utilisateur, droits `0600`.
- Le fichier est placé **hors** du répertoire de l'application (refusé sinon) et, de préférence, hors du répertoire des sauvegardes : une copie des archives ne doit jamais emporter la clé.
- Chemin **absolu** dans `GESTOK_SAUVEGARDE_CLE_FICHIER`.

Le module refuse une clé : chemin relatif, fichier absent, droits ouverts au groupe ou aux autres, fichier situé dans l'application, contenu qui n'est pas exactement 32 octets encodés en base64.

## 3. Création de la clé (une seule fois)

Sur le serveur, sous l'utilisateur de l'application (exemple `www-data`) :

```bash
sudo install -d -m 0700 -o www-data -g www-data /etc/gestok
```

```bash
sudo -u www-data sh -c 'umask 077; php -r "echo base64_encode(random_bytes(32)), PHP_EOL;" > /etc/gestok/sauvegarde.cle'
```

```bash
sudo ls -l /etc/gestok/sauvegarde.cle
```

Le résultat attendu est `-rw------- www-data www-data`. Puis, dans le `.env` : `GESTOK_SAUVEGARDE_CLE_FICHIER=/etc/gestok/sauvegarde.cle`, et `php artisan config:clear`.

**Immédiatement** : copier la clé sur au moins un support hors du serveur (coffre-fort de mots de passe de l'organisation, support amovible conservé sous clé, enveloppe scellée), **séparément** des copies des archives. Ne jamais l'envoyer par courriel ni la déposer dans le dépôt Git ou dans un ticket.

## 4. Conséquences d'une perte de clé

> **Sans la clé, les sauvegardes sont définitivement illisibles.** Il n'existe aucune porte dérobée, aucune procédure de récupération : c'est la garantie même du chiffrement.

| Situation | Conséquence | Conduite à tenir |
|---|---|---|
| Fichier de clé supprimé ou modifié sur le serveur, copie externe disponible | Sauvegardes et vérifications en échec (alerte « Clé de chiffrement ») ; les archives ne sont **pas** déclarées corrompues. | Remettre la copie à l'identique (même contenu, droits 0600), `php artisan config:clear`, puis vérification complète d'une sauvegarde. |
| Clé perdue **et** aucune copie | Toutes les archives existantes sont inexploitables. La base active n'est pas affectée. | Créer une nouvelle clé (§ 3), lancer **immédiatement** une sauvegarde manuelle protégée et une restauration d'essai ; les anciennes archives peuvent être supprimées (motif : perte de clé). |
| Clé divulguée (copiée par une personne non autorisée) | Toute personne disposant des archives peut lire l'intégralité des données. | Changer de clé (§ 5), puis, une fois de nouvelles sauvegardes vérifiées, supprimer les anciennes archives et leurs copies externes. |
| Perte du serveur | Restauration possible **seulement** si les archives et la clé ont été copiées hors du serveur. | Voir la reprise après perte du serveur dans [`PROCEDURES_RESTAURATION_INCIDENTS_GESTOK.md`](PROCEDURES_RESTAURATION_INCIDENTS_GESTOK.md). |

## 5. Changement de clé (exceptionnel)

1. Créer une nouvelle clé dans un nouveau fichier (§ 3), et en faire la copie externe.
2. Dans le `.env` : `GESTOK_SAUVEGARDE_CLE_FICHIER` = nouveau fichier ; `GESTOK_SAUVEGARDE_CLES_ANCIENNES` = ancien fichier (plusieurs chemins séparés par des virgules). `php artisan config:clear`.
3. Les nouvelles sauvegardes utilisent la nouvelle clé ; les anciennes restent vérifiables et restaurables grâce à l'ancienne (reconnue par son identifiant).
4. Lorsque plus aucune archive conservée n'utilise l'ancienne clé (colonne « Clé » de la fiche d'une sauvegarde), la retirer de `GESTOK_SAUVEGARDE_CLES_ANCIENNES`.

En cas de clé divulguée, l'ancienne clé ne doit **pas** être conservée plus que nécessaire.

## 6. Ce que le chiffrement ne couvre pas

- La base active elle-même (chiffrement au repos du serveur de base de données : hors périmètre).
- Le fichier `.env` et ses secrets (mot de passe de la base, du compte de restauration).
- Une personne disposant de l'accès administrateur au serveur, qui peut lire la clé : la protection porte sur les **copies** des archives (support externe, disque récupéré, copie involontaire).

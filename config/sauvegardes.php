<?php

/*
|--------------------------------------------------------------------------
| Module de sauvegarde et de restauration de GESTOCK
|--------------------------------------------------------------------------
|
| Toutes les valeurs sensibles ou propres au serveur sont lues dans le .env
| du serveur. Aucune valeur par défaut n'est donnée pour le stockage ni pour
| la clé : tant qu'ils ne sont pas configurés, le module refuse de fonctionner.
| Voir docs/SAUVEGARDE_RESTAURATION_GESTOCK.md.
|
*/

return [

    /*
    | Répertoire de stockage des archives. Chemin ABSOLU, créé par
    | l'administrateur, hors de l'application (ni public/, ni dépôt Git), avec
    | des droits 0700. Le stockage est local, sur le même disque que le
    | serveur : il ne protège PAS contre la panne de ce disque.
    */
    'chemin' => env('GESTOK_SAUVEGARDE_CHEMIN'),

    /*
    | Fichier contenant la clé de chiffrement (32 octets encodés en base64),
    | hors de l'application, droits 0400 ou 0600. Clés anciennes (fichiers
    | séparés par des virgules) : utilisées seulement pour déchiffrer les
    | archives produites avant une rotation.
    */
    'cle_fichier' => env('GESTOK_SAUVEGARDE_CLE_FICHIER'),
    'cles_anciennes' => array_values(array_filter(array_map('trim', explode(',', (string) env('GESTOK_SAUVEGARDE_CLES_ANCIENNES', ''))))),

    /*
    | Outils clients (chemins). Vides : détection automatique selon le moteur
    | (MariaDB : mariadb-dump / mariadb ; MySQL : mysqldump / mysql). Le
    | client doit être de la même famille et d'une version majeure au moins
    | égale à celle du serveur.
    */
    'outils' => [
        'dump' => env('GESTOK_SAUVEGARDE_OUTIL_DUMP'),
        'client' => env('GESTOK_SAUVEGARDE_OUTIL_CLIENT'),
        'php' => env('GESTOK_SAUVEGARDE_PHP', PHP_BINARY),
    ],

    /*
    | Compte technique DÉDIÉ à la restauration (jamais le compte de
    | l'application). Il crée les bases neuves `gestok_restauration_*` et
    | `gestok_essai_*` sur le même serveur que la base active.
    */
    'restauration' => [
        'hote' => env('GESTOK_RESTAURATION_DB_HOST', env('DB_HOST', '127.0.0.1')),
        'port' => env('GESTOK_RESTAURATION_DB_PORT', env('DB_PORT', '3306')),
        'socket' => env('GESTOK_RESTAURATION_DB_SOCKET', env('DB_SOCKET', '')),
        'utilisateur' => env('GESTOK_RESTAURATION_DB_USERNAME'),
        'mot_de_passe' => env('GESTOK_RESTAURATION_DB_PASSWORD'),
    ],

    /* Commit applicatif déployé (inscrit dans les manifestes) ; à défaut, lu dans .git s'il existe. */
    'commit' => env('GESTOK_COMMIT'),

    /* Durée maximale d'un processus externe (secondes). */
    'delai_processus' => (int) env('GESTOK_SAUVEGARDE_DELAI', 21600),

    /* Le planificateur est considéré inactif au-delà de ce délai (minutes). */
    'alerte_planificateur_minutes' => (int) env('GESTOK_SAUVEGARDE_ALERTE_PLANIFICATEUR', 10),
];

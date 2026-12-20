<?php

/*
|--------------------------------------------------------------------------
| Paramètres propres à GESTOK
|--------------------------------------------------------------------------
|
| Les valeurs sensibles sont lues dans le fichier .env du serveur et ne
| doivent jamais être écrites dans le code source (lot 1, L1-5).
|
*/

return [

    /*
    | Mot de passe initial attribué aux comptes importés (UsersImport) et par
    | la commande de rotation gestok:mots-de-passe-exposes. L'utilisateur doit
    | le changer à sa première connexion (force_password_change).
    */
    'mot_de_passe_initial' => env('GESTOK_MOT_DE_PASSE_INITIAL'),

    /*
    | Mot de passe des comptes créés par database/seeders/UserSeeder
    | (installation uniquement). Changement obligatoire à la première connexion.
    */
    'seed_mot_de_passe' => env('GESTOK_SEED_MOT_DE_PASSE'),

    /*
    | Comptes techniques ou particuliers DÉCLARÉS (adresses e-mail ou
    | identifiants, séparés par des virgules) : exclus de toute attribution
    | automatique de rôle (régularisation E11). Décision humaine, jamais
    | déduite.
    */
    /*
    | Version officielle de l'application, affichée dans le pied de page
    | (rien n'est affiché si elle n'est pas définie).
    */
    'version' => env('GESTOK_VERSION'),

    'comptes_techniques' => array_values(array_filter(array_map('trim', explode(',', (string) env('GESTOK_COMPTES_TECHNIQUES', ''))))),


    /*
    |--------------------------------------------------------------------------
    | Notifications (lot L2, A-30)
    |--------------------------------------------------------------------------
    |
    | Notifications internes toujours actives. Courriel en option : activer
    | GESTOK_NOTIFICATIONS_COURRIEL=true seulement après configuration et essai
    | du serveur SMTP (MAIL_*). Relances quotidiennes (gestok:relances) au-delà
    | des seuils de retard en jours ouvrés ; aucune relance ne clôture un
    | dossier. Réception non confirmée : relance après N jours ouvrés.
    |
    */
    'notifications' => [
        'courriel' => (bool) env('GESTOK_NOTIFICATIONS_COURRIEL', false),
        'relance_reception_jours_ouvres' => (int) env('GESTOK_RELANCE_RECEPTION_JOURS', 5),
    ],
];

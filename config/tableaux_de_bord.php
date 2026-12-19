<?php

/*
|--------------------------------------------------------------------------
| Tableaux de bord par profil (dossier de validation, version 4)
|--------------------------------------------------------------------------
|
| Q4 et Q4-P1 (décisions validées) : seuil d'alerte de retard, en jours
| ouvrés, indépendant pour chaque étape de validation des DEMANDES. Valeur
| initiale : 3 jours ouvrés pour chaque étape. Aucun écran de réglage : la
| valeur se modifie ici, ou par la variable d'environnement correspondante.
|
| Jours ouvrés : du lundi au vendredi, hors jours fériés du Burkina Faso
| listés ci-dessous (décision validée du 30/11/2026).
|
| Aucun seuil ne s'applique au traitement des commandes.
|
*/

return [

    'seuils_retard_jours_ouvres' => [
        // Départ : dernière soumission ou nouvelle soumission.
        'superieur' => (int) env('GESTOK_SEUIL_RETARD_SUPERIEUR', 3),
        // Départ : validation du supérieur.
        'gestionnaire' => (int) env('GESTOK_SEUIL_RETARD_GESTIONNAIRE', 3),
        // Départ : validation du gestionnaire ou dernière modification des quantités.
        'validation_finale' => (int) env('GESTOK_SEUIL_RETARD_VALIDATION_FINALE', 3),
    ],

    // P-ADM : alerte des remplacements temporaires officiels expirant sous N jours.
    'alerte_remplacements_jours' => 7,

    /*
    |--------------------------------------------------------------------------
    | Jours fériés, chômés et payés du Burkina Faso
    |--------------------------------------------------------------------------
    |
    | Lot JF (JF-5) : cette liste n'est plus lue par l'application. Elle est la
    | REPRISE INITIALE recopiée en base par la migration
    | 2026_12_19_000001_creer_le_parametrage_des_jours_feries ; les jours fériés
    | se gèrent ensuite dans l'écran « Jours fériés » (Admin et SuperAdmin), qui
    | est la seule source de vérité. Modifier cette liste après la migration
    | n'a aucun effet.
    |
    | Liste ANNUELLE, tenue À LA MAIN à partir des dates officiellement
    | publiées. Aucune date n'est calculée par l'application : les fêtes
    | mobiles (Ascension, Aïd el-Fitr, Tabaski, Maouloud) sont ajoutées
    | lorsque leur date est officiellement fixée.
    |
    | Base légale : loi n° 001-2026/ALT du 9 janvier 2026 (onze jours chômés et
    | payés : 1er janvier, 8 mars, 1er mai, 15 mai, Ascension, 15 août,
    | 11 décembre, 25 décembre, Ramadan (Aïd el-Fitr), Tabaski, Maouloud). Les
    | 3 janvier, 4 et 5 août, 15 octobre, 31 octobre et 1er novembre sont des
    | journées de commémoration NON chômées. Le lendemain d'une fête tombant
    | un dimanche n'est plus chômé. Toute autre journée déclarée chômée et
    | payée par communiqué ministériel doit être ajoutée ici.
    |
    | Format : année => ['complet' => bool, 'dates' => ['AAAA-MM-JJ' => libellé]].
    | « complet » n'est mis à true que lorsque TOUTES les dates de l'année sont
    | connues (fêtes mobiles comprises). Une année absente ou incomplète est
    | signalée dans le journal de l'application ; seules les dates présentes
    | sont alors exclues du décompte. Une entrée mal formée est ignorée.
    |
    | Sources : voir docs/RAPPORT_JOURS_FERIES.md.
    |
    */
    'jours_feries' => [

        2026 => [
            'complet' => true,
            'dates' => [
                '2026-01-01' => 'Jour de l’an',
                '2026-03-08' => 'Journée internationale de la femme',
                '2026-03-20' => 'Aïd el-Fitr (fin du Ramadan), communiqué du 19/03/2026',
                '2026-05-01' => 'Fête du travail',
                '2026-05-14' => 'Ascension',
                '2026-05-15' => 'Journée des coutumes et traditions',
                '2026-05-27' => 'Tabaski (Aïd el-Kébir), date fixée par la FAIB',
                '2026-08-15' => 'Assomption',
                '2026-08-26' => 'Maouloud, communiqué du 24/08/2026',
                '2026-12-11' => 'Fête nationale (proclamation de la République)',
                '2026-12-25' => 'Noël',
            ],
        ],

        // Dates fixes de la loi seulement : l'Ascension, l'Aïd el-Fitr, la
        // Tabaski et le Maouloud 2027 seront ajoutés dès leur publication.
        2027 => [
            'complet' => false,
            'dates' => [
                '2027-01-01' => 'Jour de l’an',
                '2027-03-08' => 'Journée internationale de la femme',
                '2027-05-01' => 'Fête du travail',
                '2027-05-15' => 'Journée des coutumes et traditions',
                '2027-08-15' => 'Assomption',
                '2027-12-11' => 'Fête nationale (proclamation de la République)',
                '2027-12-25' => 'Noël',
            ],
        ],

    ],

];

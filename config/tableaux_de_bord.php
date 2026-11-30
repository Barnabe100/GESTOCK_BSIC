<?php

/*
|--------------------------------------------------------------------------
| Tableaux de bord par profil (dossier de validation, version 4)
|--------------------------------------------------------------------------
|
| Q4 et Q4-P1 (décisions validées) : seuil d'alerte de retard, en jours
| ouvrés (du lundi au vendredi), indépendant pour chaque étape de validation
| des DEMANDES. Valeur initiale : 3 jours ouvrés pour chaque étape. Aucun
| écran de réglage : la valeur se modifie ici, ou par la variable
| d'environnement correspondante.
|
| Aucun seuil ne s'applique au traitement des commandes.
|
| Jours fériés : GESTOK ne possède aucun calendrier des jours fériés ; ils ne
| sont donc pas déduits (voir le rapport de développement).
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

];

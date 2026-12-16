<?php

namespace App\Http\Controllers\Etats;

/** Messages et identifiants des états, partagés par les contrôleurs et l'écran des états. */
final class MessagesEtats
{
    public const AUCUNE_DONNEE = 'Aucune donnée disponible pour la période et les critères sélectionnés. Veuillez modifier vos critères et réessayer.';

    public const CRITERES_INVALIDES = 'Les critères saisis sont invalides. Veuillez les corriger, puis réessayer.';

    public const ERREUR_TECHNIQUE = 'Une erreur technique est survenue pendant la génération de l\'état. Veuillez réessayer ; si le problème persiste, contactez l\'administrateur.';

    /** Identifiant de l'état => [modale, champ date début, champ date fin, champ filtre éventuel]. */
    public const ETATS = [
        'stock_quantite' => ['#etatStockModal', '#date_debut', '#date_fin', null],
        'stock_valorise' => ['#etatStockValoriseModal', '#date_debut_valorise', '#date_fin_valorise', null],
        'entrees' => ['#etatEntreesStockModal', '#date_debut_entree', '#date_fin_entree', null],
        'sorties' => ['#etatSortiesStockModal', '#date_debut_sortie', '#date_fin_sortie', ['article_id', '#article_sortie']],
        'stock_final' => ['#etatStockFinalModal', '#date_debut_stock_final', '#date_fin_stock_final', null],
        'ajustements' => ['#etatAjustementsInventaireModal', '#date_debut_ajustement', '#date_fin_ajustement', null],
        'demandes_agence' => ['#etatDemandesAgenceModal', '#formDemandesAgence [name=date_debut]', '#formDemandesAgence [name=date_fin]', ['agence_id', '#demande_agence']],
        'demandes_departement' => ['#etatDemandesDepartementModal', '#formDemandesDepartement [name=date_debut]', '#formDemandesDepartement [name=date_fin]', ['departement_id', '#demande_departement']],
    ];
}

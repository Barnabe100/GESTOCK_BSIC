<?php

namespace App\Interface;

use App\Models\Demande;
use App\Models\User;

/**
 * Lot E1.3 : actions métier d'une demande disponibles pour un utilisateur,
 * calculées en un seul endroit à partir des MÊMES règles que les contrôleurs
 * (politiques DemandePolicy, statut et indicateurs exigés par chaque route).
 *
 * Sert à l'affichage (détail de la demande) : les routes gardent leurs
 * propres contrôles serveur, qui restent la seule protection réelle.
 */
final class ActionsDemande
{
    public const MODIFIER = 'modifier';
    public const SOUMETTRE = 'soumettre';
    public const VALIDER_SUPERIEUR = 'valider_superieur';
    public const REJETER_SUPERIEUR = 'rejeter_superieur';
    public const VALIDER_GESTIONNAIRE = 'valider_gestionnaire';
    public const REJETER_GESTIONNAIRE = 'rejeter_gestionnaire';
    public const VALIDER_FINALE = 'valider_finale';
    public const REJETER_FINALE = 'rejeter_finale';
    public const ACCEPTER_QUANTITES = 'accepter_quantites';
    public const LIVRER = 'livrer';
    public const CONFIRMER_RECEPTION = 'confirmer_reception';
    public const ARCHIVER = 'archiver';

    /** @return array<string, bool> action => autorisée */
    public static function pour(User $u, Demande $d): array
    {
        $enCours = ! $d->validation_finale && ! $d->livraison;

        return [
            // DemandeController::edit/update : policy update (propriétaire, avant le supérieur).
            self::MODIFIER => $u->can('update', $d),
            // DemandeController::soumettre : propriétaire, « En préparation », au moins un article.
            self::SOUMETTRE => $u->can('soumettre', $d) && $d->statut === 'En préparation' && $d->articles->isNotEmpty(),
            self::VALIDER_SUPERIEUR => $d->statut === 'En attente supérieur' && ! $d->validation_superieur && $u->can('deciderSuperieur', $d),
            self::REJETER_SUPERIEUR => $d->statut === 'En attente supérieur' && $u->can('deciderSuperieur', $d),
            // DemandeController::valider : à l'étape du gestionnaire (y compris après un rejet final).
            self::VALIDER_GESTIONNAIRE => $d->statut === 'En attente gestionnaire' && $d->validation_superieur && $enCours && $u->can('deciderGestionnaire', $d),
            self::REJETER_GESTIONNAIRE => $d->statut === 'En attente gestionnaire' && $u->can('deciderGestionnaire', $d),
            self::VALIDER_FINALE => $d->statut === 'En attente validation finale' && $d->validation_gestionnaire && $enCours && $u->can('deciderFinale', $d),
            self::REJETER_FINALE => $d->statut === 'En attente validation finale' && $enCours && $u->can('deciderFinale', $d),
            // DemandeController::validerDemandeur : statut « En attente accord demandeur ».
            self::ACCEPTER_QUANTITES => $d->statut === 'En attente accord demandeur' && $d->validation_gestionnaire && $enCours && $u->can('accepterQuantites', $d),
            // DemandeController::livrer : policy livrer, validation finale faite, pas encore livrée.
            self::LIVRER => $d->statut === 'En attente livraison' && $d->validation_finale && ! $d->livraison && $u->can('livrer', $d),
            self::CONFIRMER_RECEPTION => $u->can('confirmerReception', $d),
            // DemandeController::destroy : policy delete (archivage).
            self::ARCHIVER => ! $d->archiver && ! $d->estLivree() && $u->can('delete', $d),
        ];
    }

    /** @return list<string> */
    public static function disponibles(User $u, Demande $d): array
    {
        return array_keys(array_filter(self::pour($u, $d)));
    }
}

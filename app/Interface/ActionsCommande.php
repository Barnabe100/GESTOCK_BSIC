<?php

namespace App\Interface;

use App\Autorisation\Capacites;
use App\Models\Commande;
use App\Models\User;

/**
 * Lot E1.3 et E3 : actions métier d'une commande disponibles pour un
 * utilisateur, calculées en un seul endroit à partir des MÊMES règles que
 * les routes (capacités, statut, décision 3.6) ; utilisées par la LISTE et
 * par le DÉTAIL, qui appellent les mêmes routes. Les contrôles serveur des
 * routes restent la seule protection réelle.
 */
final class ActionsCommande
{
    public const MODIFIER = 'modifier';
    public const SOUMETTRE = 'soumettre';
    public const VALIDER = 'valider';
    public const REJETER = 'rejeter';
    public const RECEPTIONNER = 'receptionner';
    public const ARCHIVER = 'archiver';
    public const SOLDER = 'solder';
    public const ANNULER = 'annuler';

    /** @return array<string, bool> action => autorisée */
    public static function pour(User $u, Commande $c): array
    {
        $cloturable = Capacites::autorise($u, 'cloturer-commandes') && $c->validation && ! $c->livraison
            && ! $c->archiver && ! $c->estCloturee();
        $decisionPossible = $c->statut === Commande::STATUT_PRETE && ! $c->validation && ! $c->livraison
            && (int) $c->soumise_par !== (int) $u->id;

        return [
            // CommandeController::edit/update : preparer-commandes, « En préparation » (Q2).
            self::MODIFIER => Capacites::autorise($u, 'preparer-commandes') && $c->estModifiable(),
            // CommandeController::soumettre : soumettre-commandes, en préparation, lignes, montant réparti.
            self::SOUMETTRE => Capacites::autorise($u, 'soumettre-commandes') && $c->estModifiable()
                && $c->articles->isNotEmpty()
                && (float) $c->articles->sum(fn ($l) => $l->quantite * $l->prix_unitaire) == (float) $c->montant,
            // CommandeController::valider et ::rejeter : valider-commandes, « Prête pour validation »,
            // jamais par la personne qui a soumis (décision 3.6).
            self::VALIDER => $decisionPossible && Capacites::autorise($u, 'valider-commandes'),
            self::REJETER => $decisionPossible && Capacites::autorise($u, 'valider-commandes'),
            // CommandeController::livrer : receptionner-commandes, commande validée, reste à recevoir.
            self::RECEPTIONNER => Capacites::autorise($u, 'receptionner-commandes') && $c->validation
                && ! $c->estCloturee() && $c->articles->sum('quantite_restante') > 0,
            // CommandeController::destroy : supprimer-commandes, jamais une commande validée.
            self::ARCHIVER => Capacites::autorise($u, 'supprimer-commandes') && ! $c->validation && ! $c->archiver,
            // Lot I : CommandeController::solder / ::annuler : cloturer-commandes, commande validée,
            // non close, pas entièrement reçue ; solde si une partie a été reçue, annulation sinon.
            self::SOLDER => $cloturable && $c->articles->sum('quantite_livree') > 0,
            self::ANNULER => $cloturable && (int) $c->articles->sum('quantite_livree') === 0,
        ];
    }

    /** @return list<string> */
    public static function disponibles(User $u, Commande $c): array
    {
        return array_keys(array_filter(self::pour($u, $c)));
    }
}

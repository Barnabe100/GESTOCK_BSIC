<?php

namespace App\Stock\Registre;

use App\Models\Commande;
use App\Models\Demande;
use App\Models\Inventaire;
use App\Stock\OrigineMouvement;
use DateTimeInterface;

/**
 * Origine d'une écriture du registre : type et entité source, référence,
 * motif, auteur, date du mouvement et, pour une réception, coût unitaire.
 *
 * Les fabriques reproduisent EXACTEMENT les valeurs écrites aujourd'hui par
 * les opérations existantes (motifs, références, origines), pour que leur
 * migration vers le registre ne change aucun mouvement. Le contrôle
 * d'existence de la source reste dans MouvementStock::saving.
 *
 * H3 (D-02) : la date est imposée par construction. Livraison, mise au rebut
 * et ajustement d'inventaire sont datés du jour (fuseau de l'application),
 * sans paramètre de date ; seule la réception porte une date saisie, bornée
 * par RegistreStock, et la date de la commande (`dateMinimale`).
 */
final class OrigineOperation
{
    private function __construct(
        public readonly string $type,
        public readonly ?int $sourceId,
        public readonly ?string $reference,
        public readonly ?string $motif,
        public readonly string|DateTimeInterface $date,
        public readonly ?int $utilisateurId,
        public readonly ?float $prixUnitaire = null,
        public readonly ?string $dateMinimale = null,
    ) {
    }

    /**
     * Réception (CommandeController::livrer) : motif « Réception commande N° … », date saisie, prix de la ligne.
     * H3 : la date de la commande est transmise comme borne minimale de la réception.
     */
    public static function commande(Commande $commande, ?float $prixUnitaire, string|DateTimeInterface $date, ?int $utilisateurId): self
    {
        $dateCommande = $commande->date instanceof DateTimeInterface
            ? $commande->date->format('Y-m-d')
            : ($commande->date !== null ? substr((string) $commande->date, 0, 10) : null);

        return new self(OrigineMouvement::COMMANDE, (int) $commande->id, $commande->numero_bon_commande,
            'Réception commande N° '.$commande->numero_bon_commande, $date, $utilisateurId, $prixUnitaire, $dateCommande);
    }

    /** Livraison (DemandeController::livrer) : motif historique ; H3 : date du jour imposée (maintenant). */
    public static function demande(Demande $demande, ?int $utilisateurId): self
    {
        return new self(OrigineMouvement::DEMANDE, (int) $demande->id, $demande->numero,
            OrigineMouvement::motifLivraisonDemande($demande), now(), $utilisateurId);
    }

    /** Mise au rebut (ArticleController::miseRebut) : origine sans entité source, motif saisi ; H3 : date du jour imposée. */
    public static function miseAuRebut(string $motif, ?int $utilisateurId): self
    {
        return new self(OrigineMouvement::MISE_AU_REBUT, null, null, $motif, now()->toDateString(), $utilisateurId);
    }

    /** Ajustement d'inventaire (GestionInventaires::valider) : motif construit selon le sens de l'écart ; H3 : date du jour imposée. */
    public static function inventaire(Inventaire $inventaire, ?int $utilisateurId): self
    {
        return new self(OrigineMouvement::INVENTAIRE, (int) $inventaire->id, $inventaire->reference,
            null, now()->toDateString(), $utilisateurId);
    }

    /** Motif historique d'un ajustement d'inventaire. */
    public function motifAjustement(int $ecart): string
    {
        return sprintf('Ajustement d’inventaire %s (%s)', $this->reference, $ecart > 0 ? 'surplus' : 'manque');
    }
}

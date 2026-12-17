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
    ) {
    }

    /** Réception (CommandeController::livrer) : motif « Réception commande N° … », date saisie, prix de la ligne. */
    public static function commande(Commande $commande, ?float $prixUnitaire, string|DateTimeInterface $date, ?int $utilisateurId): self
    {
        return new self(OrigineMouvement::COMMANDE, (int) $commande->id, $commande->numero_bon_commande,
            'Réception commande N° '.$commande->numero_bon_commande, $date, $utilisateurId, $prixUnitaire);
    }

    /** Livraison (DemandeController::livrer) : motif historique, date = maintenant par défaut. */
    public static function demande(Demande $demande, ?int $utilisateurId, string|DateTimeInterface|null $date = null): self
    {
        return new self(OrigineMouvement::DEMANDE, (int) $demande->id, $demande->numero,
            OrigineMouvement::motifLivraisonDemande($demande), $date ?? now(), $utilisateurId);
    }

    /** Mise au rebut (ArticleController::miseRebut) : origine sans entité source, motif et date saisis. */
    public static function miseAuRebut(string $motif, string|DateTimeInterface $date, ?int $utilisateurId): self
    {
        return new self(OrigineMouvement::MISE_AU_REBUT, null, null, $motif, $date, $utilisateurId);
    }

    /** Ajustement d'inventaire (GestionInventaires::valider) : motif construit selon le sens de l'écart. */
    public static function inventaire(Inventaire $inventaire, ?int $utilisateurId, string|DateTimeInterface|null $date = null): self
    {
        return new self(OrigineMouvement::INVENTAIRE, (int) $inventaire->id, $inventaire->reference,
            null, $date ?? now()->toDateString(), $utilisateurId);
    }

    /** Motif historique d'un ajustement d'inventaire. */
    public function motifAjustement(int $ecart): string
    {
        return sprintf('Ajustement d’inventaire %s (%s)', $this->reference, $ecart > 0 ? 'surplus' : 'manque');
    }
}

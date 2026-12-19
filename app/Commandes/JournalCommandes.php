<?php

namespace App\Commandes;

use App\Models\Commande;
use App\Models\HistoriqueCommande;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use LogicException;

/**
 * Seul point d'écriture du journal des commandes (lot C), sur le modèle de
 * App\Demandes\JournalDemandes : contrôles faits par l'appelant AVANT
 * l'écriture, écriture DANS la transaction de l'opération (sinon refus).
 */
class JournalCommandes
{
    public const SOUMISSION = 'soumission';
    public const NOUVELLE_SOUMISSION = 'nouvelle_soumission';
    public const REJET = 'rejet';
    public const VALIDATION = 'validation';
    /** Lot I (E-02) : clôture d'une commande validée avec reliquat. */
    public const SOLDE = 'solde';
    /** Lot I (E-02) : clôture d'une commande validée sans réception. */
    public const ANNULATION = 'annulation';
    /** M-03 : archivage motivé d'une commande non validée. */
    public const ARCHIVAGE = 'archivage';

    public const LIBELLES_ACTIONS = [
        self::SOUMISSION => 'Soumission pour validation',
        self::NOUVELLE_SOUMISSION => 'Nouvelle soumission après correction',
        self::REJET => 'Rejet par le validateur',
        self::VALIDATION => 'Validation',
        self::SOLDE => 'Commande soldée (reliquat abandonné)',
        self::ANNULATION => 'Commande annulée',
        self::ARCHIVAGE => 'Archivage de la commande',
    ];

    public function consigner(Commande $commande, string $action, ?string $statutAvant, ?string $motif = null, ?array $donnees = null, ?User $auteur = null): HistoriqueCommande
    {
        if (! isset(self::LIBELLES_ACTIONS[$action])) {
            throw new LogicException("Action de journal inconnue : {$action}.");
        }

        if (DB::transactionLevel() === 0) {
            throw new LogicException('Le journal des commandes doit être écrit dans la transaction de l’opération métier.');
        }

        $auteur ??= auth()->user();

        $historique = HistoriqueCommande::create([
            'commande_id' => $commande->id,
            'action' => $action,
            'statut_avant' => $statutAvant,
            'statut_apres' => $commande->statut,
            'motif' => $motif,
            'donnees' => $donnees,
            'effectue_par' => $auteur?->id,
            'auteur' => $auteur ? trim($auteur->prenom.' '.$auteur->name) : null,
            'created_at' => now(),
        ]);

        // Lot L2 (A-30) : notification après la validation de la transaction.
        DB::afterCommit(fn () => rescue(fn () => app(\App\Notifications\Notificateur::class)->commande($historique)));

        return $historique;
    }

    public function aDejaEteRejetee(Commande $commande): bool
    {
        return HistoriqueCommande::where('commande_id', $commande->id)->where('action', self::REJET)->exists();
    }

    /** Motif actif : dernier événement = rejet, tant que la commande est en préparation. */
    public function motifActif(Commande $commande): ?HistoriqueCommande
    {
        if ($commande->statut !== 'En préparation') {
            return null;
        }

        $dernier = HistoriqueCommande::where('commande_id', $commande->id)->orderByDesc('id')->first();

        return $dernier && $dernier->estUnRejet() ? $dernier : null;
    }
}

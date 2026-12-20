<?php

namespace App\Demandes;

use App\Models\Demande;
use App\Models\HistoriqueDemande;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use LogicException;

/**
 * Seul point d'écriture du journal des décisions des demandes (D6), sur le
 * modèle de App\Autorisation\JournalRoles.
 *
 * - L'appelant fait ses contrôles de droits et d'état AVANT d'écrire.
 * - L'écriture a lieu DANS la transaction de l'opération métier : si le journal
 *   échoue, l'opération est annulée (atomicité exigée par D6). Un appel hors
 *   transaction est refusé.
 * - Le motif de rejet actif (D7) se déduit du journal, jamais des anciennes
 *   colonnes commentaire_* (D10).
 */
class JournalDemandes
{
    public const CREATION = 'creation';
    public const SOUMISSION = 'soumission';
    public const NOUVELLE_SOUMISSION = 'nouvelle_soumission';
    public const VALIDATION_SUPERIEUR = 'validation_superieur';
    public const REJET_SUPERIEUR = 'rejet_superieur';
    public const VALIDATION_GESTIONNAIRE = 'validation_gestionnaire';
    public const MODIFICATION_QUANTITES = 'modification_quantites';
    public const REJET_GESTIONNAIRE = 'rejet_gestionnaire';
    public const VALIDATION_FINALE = 'validation_finale';
    public const REJET_FINAL = 'rejet_final';
    /** D2 et D3 : le gestionnaire renvoie au valideur final une demande qu'il a rejetée. */
    public const NOUVELLE_SOUMISSION_FINALE = 'nouvelle_soumission_finale';
    public const LIVRAISON = 'livraison';
    public const RECEPTION = 'reception';
    /** E2 (M-01, A-31 « N01 conservée et tracée ») : ligne ajoutée, modifiée ou retirée après la soumission. */
    public const MODIFICATION_LIGNES = 'modification_lignes';
    /** Arbitrage métier : en-tête (objet, description) modifié après la soumission. */
    public const MODIFICATION_ENTETE = 'modification_entete';
    /** E2 (M-03) : archivage motivé par le SuperAdmin. */
    public const ARCHIVAGE = 'archivage';

    public const REJETS = [self::REJET_SUPERIEUR, self::REJET_GESTIONNAIRE, self::REJET_FINAL];

    /** Étape du circuit de chaque action. */
    public const ETAPES = [
        self::CREATION => 'demandeur',
        self::SOUMISSION => 'demandeur',
        self::NOUVELLE_SOUMISSION => 'demandeur',
        self::VALIDATION_SUPERIEUR => 'superieur',
        self::REJET_SUPERIEUR => 'superieur',
        self::VALIDATION_GESTIONNAIRE => 'gestionnaire',
        self::MODIFICATION_QUANTITES => 'gestionnaire',
        self::REJET_GESTIONNAIRE => 'gestionnaire',
        self::NOUVELLE_SOUMISSION_FINALE => 'gestionnaire',
        self::VALIDATION_FINALE => 'validation_finale',
        self::REJET_FINAL => 'validation_finale',
        self::LIVRAISON => 'livraison',
        self::RECEPTION => 'reception',
        self::MODIFICATION_LIGNES => 'demandeur',
        self::MODIFICATION_ENTETE => 'demandeur',
        self::ARCHIVAGE => 'administration',
    ];

    public const LIBELLES_ETAPES = [
        'demandeur' => 'Demandeur',
        'superieur' => 'Supérieur hiérarchique',
        'gestionnaire' => 'Gestionnaire',
        'validation_finale' => 'Valideur final',
        'livraison' => 'Livraison',
        'reception' => 'Réception',
        'administration' => 'Administration',
    ];

    public const LIBELLES_ACTIONS = [
        self::CREATION => 'Création de la demande',
        self::SOUMISSION => 'Soumission',
        self::NOUVELLE_SOUMISSION => 'Nouvelle soumission après correction',
        self::VALIDATION_SUPERIEUR => 'Validation du supérieur',
        self::REJET_SUPERIEUR => 'Rejet du supérieur',
        self::VALIDATION_GESTIONNAIRE => 'Validation du gestionnaire (quantités accordées)',
        self::MODIFICATION_QUANTITES => 'Modification des quantités accordées',
        self::REJET_GESTIONNAIRE => 'Rejet du gestionnaire',
        self::NOUVELLE_SOUMISSION_FINALE => 'Nouvelle soumission au valideur final après correction',
        self::VALIDATION_FINALE => 'Validation finale',
        self::REJET_FINAL => 'Rejet à la validation finale',
        self::LIVRAISON => 'Livraison',
        self::RECEPTION => 'Confirmation de réception',
        self::MODIFICATION_LIGNES => 'Modification des articles après soumission',
        self::MODIFICATION_ENTETE => 'Modification de l’en-tête après soumission',
        self::ARCHIVAGE => 'Archivage de la demande',
    ];

    /** D5 : longueur maximale d'un motif de rejet ou de modification. */
    public const MOTIF_MAX = 1000;

    public function consigner(
        Demande $demande,
        string $action,
        ?string $statutAvant,
        ?string $motif = null,
        ?array $donnees = null,
        ?User $auteur = null
    ): HistoriqueDemande {
        if (! isset(self::ETAPES[$action])) {
            throw new LogicException("Action de journal inconnue : {$action}.");
        }

        if (DB::transactionLevel() === 0) {
            throw new LogicException('Le journal des demandes doit être écrit dans la transaction de l’opération métier.');
        }

        $auteur ??= auth()->user();

        $historique = HistoriqueDemande::create([
            'demande_id' => $demande->id,
            'action' => $action,
            'etape' => self::ETAPES[$action],
            'statut_avant' => $statutAvant,
            'statut_apres' => $demande->statut,
            'motif' => $motif,
            'donnees' => $donnees,
            'effectue_par' => $auteur?->id,
            'auteur' => $auteur ? trim($auteur->prenom.' '.$auteur->name) : null,
            'created_at' => now(),
        ]);

        // Lot L2 (A-30) : notification après la validation de la transaction
        // (aucune notification si l'opération est annulée).
        DB::afterCommit(fn () => rescue(fn () => app(\App\Notifications\Notificateur::class)->demande($historique)));

        return $historique;
    }

    /**
     * D5 : motif obligatoire (non vide une fois les espaces retirés), 1 000
     * caractères au plus. Renvoie le motif nettoyé, ou le message d'erreur.
     *
     * @return array{0: ?string, 1: ?string} [motif, erreur]
     */
    public static function validerMotif(mixed $motif, string $objet = 'Le motif du rejet'): array
    {
        // Espaces superflus en début et en fin retirés (y compris les espaces
        // insécables) ; le contenu et les retours à la ligne sont conservés.
        $motif = is_string($motif) ? (string) preg_replace('/^[\s\x{00A0}\x{202F}]+|[\s\x{00A0}\x{202F}]+$/u', '', $motif) : '';

        if ($motif === '') {
            return [null, "{$objet} est obligatoire."];
        }

        if (mb_strlen($motif) > self::MOTIF_MAX) {
            return [null, sprintf('%s ne peut pas dépasser %s caractères.', $objet, number_format(self::MOTIF_MAX, 0, ',', ' '))];
        }

        return [$motif, null];
    }

    /** La demande a-t-elle déjà été rejetée (selon le journal) ? */
    public function aDejaEteRejetee(Demande $demande): bool
    {
        return HistoriqueDemande::where('demande_id', $demande->id)->whereIn('action', self::REJETS)->exists();
    }

    /**
     * D2 (décision Q1) : statut dans lequel une demande attend la correction
     * après un rejet de ce niveau. Rejets du supérieur et du gestionnaire :
     * retour au demandeur (« En préparation ») ; rejet final : retour au
     * gestionnaire (« En attente gestionnaire »), le journal distinguant ce cas.
     */
    public static function statutApresRejet(string $action): string
    {
        return $action === self::REJET_FINAL ? 'En attente gestionnaire' : 'En préparation';
    }

    /**
     * Statuts où un rejet de ce niveau attend sa correction. Compatibilité :
     * un rejet final enregistré AVANT le lot D a remis la demande « En
     * préparation » (ancienne règle) ; il reste actif pour le demandeur.
     *
     * @return list<string>
     */
    public static function statutsDeCorrection(string $action): array
    {
        return array_values(array_unique([self::statutApresRejet($action), 'En préparation']));
    }

    /**
     * D7 et D4 : motif de rejet actif = dernier événement du journal s'il s'agit
     * d'un rejet ET que la demande est encore au statut de correction de ce
     * rejet (statutsDeCorrection). Toute décision ajoutée après le rejet (nouvelle
     * soumission, nouvelle transmission au valideur final, autre rejet) le rend
     * inactif sans l'effacer.
     */
    public function motifActif(Demande $demande): ?HistoriqueDemande
    {
        if (! in_array($demande->statut, ['En préparation', 'En attente gestionnaire'], true)) {
            return null;
        }

        $dernier = $this->dernierEvenement($demande);

        return $dernier && $dernier->estUnRejet() && in_array($demande->statut, self::statutsDeCorrection($dernier->action), true)
            ? $dernier
            : null;
    }

    /** Rejet à corriger par le DEMANDEUR (demande en préparation). */
    public function rejetACorrigerParLeDemandeur(Demande $demande): ?HistoriqueDemande
    {
        $motif = $this->motifActif($demande);

        return $motif && $demande->statut === 'En préparation' ? $motif : null;
    }

    /** D3 : la demande revient-elle au gestionnaire après un rejet final ? */
    public function estRetourneeApresRejetFinal(Demande $demande): bool
    {
        return $demande->statut === 'En attente gestionnaire'
            && $this->dernierEvenement($demande)?->action === self::REJET_FINAL;
    }

    private function dernierEvenement(Demande $demande): ?HistoriqueDemande
    {
        return $demande->relationLoaded('historique')
            ? $demande->historique->sortByDesc('id')->first()
            : HistoriqueDemande::where('demande_id', $demande->id)->orderByDesc('id')->first();
    }
}

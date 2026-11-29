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
    public const LIVRAISON = 'livraison';
    public const RECEPTION = 'reception';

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
        self::VALIDATION_FINALE => 'validation_finale',
        self::REJET_FINAL => 'validation_finale',
        self::LIVRAISON => 'livraison',
        self::RECEPTION => 'reception',
    ];

    public const LIBELLES_ETAPES = [
        'demandeur' => 'Demandeur',
        'superieur' => 'Supérieur hiérarchique',
        'gestionnaire' => 'Gestionnaire',
        'validation_finale' => 'Valideur final',
        'livraison' => 'Livraison',
        'reception' => 'Réception',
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
        self::VALIDATION_FINALE => 'Validation finale',
        self::REJET_FINAL => 'Rejet à la validation finale',
        self::LIVRAISON => 'Livraison',
        self::RECEPTION => 'Confirmation de réception',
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

        return HistoriqueDemande::create([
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
     * D7 : motif de rejet actif = dernier événement du journal s'il s'agit d'un
     * rejet, tant que la demande est en préparation. Toute nouvelle soumission
     * (ou autre décision) ajoutée après le rejet le rend inactif sans l'effacer.
     */
    public function motifActif(Demande $demande): ?HistoriqueDemande
    {
        if ($demande->statut !== 'En préparation') {
            return null;
        }

        $dernier = $demande->relationLoaded('historique')
            ? $demande->historique->sortByDesc('id')->first()
            : HistoriqueDemande::where('demande_id', $demande->id)->orderByDesc('id')->first();

        return $dernier && $dernier->estUnRejet() ? $dernier : null;
    }
}

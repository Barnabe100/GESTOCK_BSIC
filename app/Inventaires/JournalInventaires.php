<?php

namespace App\Inventaires;

use App\Models\HistoriqueInventaire;
use App\Models\Inventaire;
use App\Models\InventaireLigne;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use LogicException;

/**
 * Seul point d'écriture du journal des inventaires (ajout seul), sur le
 * modèle de JournalCommandes : l'écriture a lieu DANS la transaction de
 * l'opération métier, sinon elle est refusée.
 */
class JournalInventaires
{
    public const CREATION = 'creation';
    public const MODIFICATION_ENTETE = 'modification_entete';
    public const AJOUT_ARTICLES = 'ajout_articles';
    public const RETRAIT_ARTICLE = 'retrait_article';
    public const DEMARRAGE = 'demarrage_comptage';
    public const SAISIE = 'saisie_quantite';
    public const CORRECTION = 'correction_quantite';
    public const MOTIF_ECART = 'motif_ecart';
    public const MOTIF_EFFACE = 'motif_efface';
    public const REGULARISATION_DEMANDEE = 'regularisation_demandee';
    public const REGULARISATION_RETIREE = 'regularisation_retiree';
    public const SOUMISSION = 'soumission';
    public const RESOUMISSION = 'resoumission';
    public const REJET = 'rejet';
    public const REPRISE = 'reprise_comptage';
    public const VALIDATION = 'validation';
    public const AJUSTEMENT = 'ajustement_cree';
    public const REGULARISATION_PROJECTION = 'regularisation_projection';
    public const REGULARISATION_SANS_EFFET = 'regularisation_sans_effet';
    public const ABANDON = 'abandon';

    public const LIBELLES = [
        self::CREATION => 'Création de l’inventaire',
        self::MODIFICATION_ENTETE => 'Modification de l’en-tête',
        self::AJOUT_ARTICLES => 'Ajout d’articles',
        self::RETRAIT_ARTICLE => 'Retrait d’un article',
        self::DEMARRAGE => 'Démarrage du comptage',
        self::SAISIE => 'Saisie d’une quantité',
        self::CORRECTION => 'Correction d’une quantité (nouveau comptage)',
        self::MOTIF_ECART => 'Motif d’écart',
        self::MOTIF_EFFACE => 'Motif d’écart effacé (écart modifié par un recomptage)',
        self::REGULARISATION_DEMANDEE => 'Régularisation de projection demandée',
        self::REGULARISATION_RETIREE => 'Régularisation de projection retirée',
        self::SOUMISSION => 'Soumission pour validation',
        self::RESOUMISSION => 'Nouvelle soumission après rejet',
        self::REJET => 'Rejet par le validateur',
        self::REPRISE => 'Reprise du comptage après rejet',
        self::VALIDATION => 'Validation',
        self::AJUSTEMENT => 'Mouvement d’ajustement créé',
        self::REGULARISATION_PROJECTION => 'Régularisation de la projection (stock disponible)',
        self::REGULARISATION_SANS_EFFET => 'Réalignement demandé sans effet (stock disponible déjà égal au registre)',
        self::ABANDON => 'Abandon',
    ];

    /**
     * Actions du contrôleur qui font entrer un inventaire dans son périmètre
     * de consultation (créé, renseigné ou soumis).
     */
    public const ACTIONS_PERIMETRE = [self::CREATION, self::SAISIE, self::CORRECTION, self::SOUMISSION, self::RESOUMISSION];

    /** Toute participation du contrôleur : interdit la validation et le rejet (non-auto-validation). */
    public const ACTIONS_PARTICIPATION = [
        self::CREATION, self::MODIFICATION_ENTETE, self::AJOUT_ARTICLES, self::RETRAIT_ARTICLE, self::DEMARRAGE,
        self::SAISIE, self::CORRECTION, self::MOTIF_ECART, self::MOTIF_EFFACE, self::REGULARISATION_DEMANDEE, self::REGULARISATION_RETIREE,
        self::SOUMISSION, self::RESOUMISSION, self::REPRISE,
    ];

    public function consigner(
        Inventaire $inventaire,
        string $action,
        ?string $statutAvant = null,
        ?InventaireLigne $ligne = null,
        ?array $avant = null,
        ?array $apres = null,
        ?string $motif = null,
        ?User $auteur = null,
    ): HistoriqueInventaire {
        if (! isset(self::LIBELLES[$action])) {
            throw new LogicException("Action de journal d'inventaire inconnue : {$action}.");
        }

        if (DB::transactionLevel() === 0) {
            throw new LogicException('Le journal des inventaires doit être écrit dans la transaction de l’opération métier.');
        }

        $auteur ??= auth()->user();

        $historique = HistoriqueInventaire::create([
            'inventaire_id' => $inventaire->id,
            'inventaire_ligne_id' => $ligne?->id,
            'reference' => $inventaire->reference,
            'action' => $action,
            'statut_avant' => $statutAvant,
            'statut_apres' => $inventaire->statut,
            'article_id' => $ligne?->article_id,
            'article' => $ligne?->article_libelle,
            'valeur_avant' => $avant,
            'valeur_apres' => $apres,
            'motif' => $motif,
            'effectue_par' => $auteur?->id,
            'auteur' => $auteur ? (trim(($auteur->prenom ?? '').' '.($auteur->name ?? '')) ?: (string) $auteur->email) : null,
            'created_at' => now(),
        ]);

        // Lot L2 (A-30) : notification après la validation de la transaction.
        DB::afterCommit(fn () => rescue(fn () => app(\App\Notifications\Notificateur::class)->inventaire($historique)));

        return $historique;
    }
}

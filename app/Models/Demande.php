<?php

namespace App\Models;

use App\Demandes\NumerotationDemandes;
use App\Models\Concerns\AIdentifiantPublic;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class Demande extends Model
{
    /** E2 (M-03) : statuts postérieurs à la livraison (archivage interdit). */
    public const STATUTS_APRES_LIVRAISON = ['En attente réception demandeur', 'Livrée - Demande clôturée'];

    /** E2 (M-03) : la demande a-t-elle été livrée ? */
    public function estLivree(): bool
    {
        return in_array($this->statut, self::STATUTS_APRES_LIVRAISON, true);
    }

    use HasFactory;
    use AIdentifiantPublic;

    /**
     * D12 : numéro métier attribué à la création, de façon centralisée et
     * atomique, puis immuable pendant toute la vie de la demande.
     */
    protected static function booted(): void
    {
        static::creating(function (Demande $demande) {
            if (empty($demande->numero)) {
                $annee = (int) ($demande->created_at ?? now())->format('Y');
                $demande->numero = app(NumerotationDemandes::class)->prochainNumero($annee);
            }
        });

        static::updating(function (Demande $demande) {
            if ($demande->isDirty('numero') && $demande->getOriginal('numero') !== null) {
                throw new \LogicException('Le numéro d’une demande ne peut pas être modifié.');
            }
        });

        // Correctif final D2 : une demande à l'origine d'un mouvement de stock
        // n'est jamais supprimée physiquement (archivage seulement).
        static::deleting(function (Demande $demande) {
            if ($demande->aGenereDesMouvementsDeStock()) {
                throw new \LogicException('Cette demande a généré des mouvements de stock : elle ne peut pas être supprimée, seulement archivée.');
            }
        });
    }

    protected $fillable = [
        'date',
        'objet',
        'description',
        'validation_gestionnaire',
        'livraison',
        'date_livraison',
        'archiver',
        'user_id',
        'superieur_id',
        'statut',
        'commentaire_superieur',
        'validation_superieur',
        'date_validation_superieur',
        'commentaire_gestionnaire',
        'date_validation_gestionnaire',
        'validation_finale',
        'confirmation_reception',
        'commentaire_reception',
        'commentaire_validation_finale',
        'gestionnaire_id',
        'validateur_final_id',
        'date_validation_finale',
        'reception_par',
        'date_reception',


    ];

    protected $casts = [
        'archiver' => 'boolean',
        'validation' => 'boolean',
        'livraison' => 'boolean',
    ];

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    /**
     * Décision métier : une demande est définitivement validée lorsque
     * validation_finale = 1 (dernier niveau du circuit, irréversible).
     * Définition unique des sorties « validées » (rapports et exports).
     */
    public function scopeDefinitivementValidees($query)
    {
        return $query->where('validation_finale', 1);
    }

    public function estDefinitivementValidee(): bool
    {
        return (bool) $this->validation_finale;
    }

    // public function articles()
    // {
    //     return $this->belongsToMany(Article::class)
    //         ->withPivot('quantite', 'archiver')
    //         ->withTimestamps();
    // }

    public function articles()
    {
        return $this->hasMany(ArticleDemande::class);
    }



    public function scopeActif($query)
    {
        return $query->where('archiver', 0);
    }

    public function superieur()
    {
        return $this->belongsTo(
            User::class,
            'superieur_id'
        );
    }

    public function gestionnaire()
    {
        return $this->belongsTo(
            User::class,
            'gestionnaire_id'
        );
    }

    public function validateurFinal()
    {
        return $this->belongsTo(
            User::class,
            'validateur_final_id'
        );
    }

    /**
     * Correctif final D2 : mouvements de stock issus de cette demande (origine
     * enregistrée, ou ancien motif exact des livraisons antérieures).
     */
    public function mouvementsDeStock()
    {
        return MouvementStock::where(function ($q) {
            $q->where(fn ($s) => $s->where('source_type', \App\Stock\OrigineMouvement::DEMANDE)->where('source_id', $this->id))
                ->orWhere(fn ($s) => $s->whereNull('source_type')->where('type', 'SORTIE')
                    ->where('motif', \App\Stock\OrigineMouvement::ancienMotifLivraisonDemande($this)));
        });
    }

    public function aGenereDesMouvementsDeStock(): bool
    {
        return $this->mouvementsDeStock()->exists();
    }

    /** D6 : journal des décisions, dans l'ordre chronologique. */
    public function historique()
    {
        return $this->hasMany(HistoriqueDemande::class)->orderBy('id');
    }

    /** Colonnes d'horodatage d'une étape et événement du journal qui les accompagne. */
    public const HORODATAGES = [
        'date_validation_superieur' => \App\Demandes\JournalDemandes::VALIDATION_SUPERIEUR,
        'date_validation_gestionnaire' => \App\Demandes\JournalDemandes::VALIDATION_GESTIONNAIRE,
        'date_validation_finale' => \App\Demandes\JournalDemandes::VALIDATION_FINALE,
        'date_reception' => \App\Demandes\JournalDemandes::RECEPTION,
    ];

    /**
     * Horodatage réel d'une étape, pour l'affichage : instant de l'événement
     * correspondant du journal (écrit dans la même transaction, toujours avec
     * l'heure), s'il porte le même jour que la colonne ; sinon la valeur de la
     * colonne telle qu'enregistrée (une date seule reste une date seule).
     * Aucune heure n'est fabriquée ; null si l'étape n'a pas eu lieu.
     */
    public function horodatage(string $colonne): mixed
    {
        $valeur = $this->getAttribute($colonne);
        if ($valeur === null || $valeur === '' || ! isset(self::HORODATAGES[$colonne])) {
            return $valeur === '' ? null : $valeur;
        }
        $jour = \App\Support\FormatDate::carbon($valeur)?->toDateString();
        $evenements = $this->relationLoaded('historique') ? $this->historique : $this->historique()->get();
        $evenement = $evenements->where('action', self::HORODATAGES[$colonne])->sortByDesc('id')->first();

        if ($evenement && $jour !== null && \Illuminate\Support\Carbon::parse($evenement->created_at)->toDateString() === $jour) {
            return \Illuminate\Support\Carbon::parse($evenement->created_at);
        }

        return $valeur;
    }

    /**
     * Anomalie C : demandes ACTUELLEMENT rejetées à un niveau donné, c'est-à-dire
     * renvoyées pour correction (en préparation, ou au gestionnaire après un
     * rejet final : D2) et dont le dernier événement du
     * journal est un rejet de ce niveau ($action : rejet_superieur,
     * rejet_gestionnaire, rejet_final). Même définition que le motif actif (D7) :
     * dès la nouvelle soumission (ou un rejet d'un autre niveau), la demande
     * quitte cette liste ; l'ancienne décision reste dans l'historique.
     */
    public function scopeRejeteeActuellementPar($query, string $action)
    {
        // D2 : après un rejet final, la demande attend le gestionnaire.
        return $query->whereIn('statut', \App\Demandes\JournalDemandes::statutsDeCorrection($action))
            ->whereExists(function ($q) use ($action) {
                $q->selectRaw('1')
                    ->from('historique_demandes as h')
                    ->whereColumn('h.demande_id', 'demandes.id')
                    ->where('h.action', $action)
                    ->whereRaw('h.id = (SELECT MAX(h2.id) FROM historique_demandes h2 WHERE h2.demande_id = demandes.id)');
            });
    }

    /**
     * B1 (décision Q5) : ordre des listes de demandes, côté serveur, du plus
     * récent au plus ancien : date de la DERNIÈRE soumission par le demandeur
     * (journal : soumission ou nouvelle soumission), à défaut date de
     * création, puis identifiant décroissant (départage stable). Remplace tout
     * tri précédent ; les filtres de la requête sont conservés.
     */
    public function scopeOrdreChronologique($query)
    {
        $actions = "'".\App\Demandes\JournalDemandes::SOUMISSION."','".\App\Demandes\JournalDemandes::NOUVELLE_SOUMISSION."'";

        return $query->reorder()
            ->orderByRaw('COALESCE((SELECT MAX(hs.created_at) FROM historique_demandes hs WHERE hs.demande_id = demandes.id AND hs.action IN ('.$actions.')), demandes.created_at) DESC')
            ->orderByDesc('demandes.id');
    }

    /** D7 : motif de rejet actif, déduit du journal (jamais des colonnes commentaire_*). */
    public function motifRejetActif(): ?HistoriqueDemande
    {
        return app(\App\Demandes\JournalDemandes::class)->motifActif($this);
    }

    public function articleDemandes()
    {
        return $this->hasMany(ArticleDemande::class);
    }

    public function receptionPar()
    {
        return $this->belongsTo(User::class, 'reception_par');
    }
}

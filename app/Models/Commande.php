<?php

namespace App\Models;

use App\Models\Concerns\AIdentifiantPublic;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class Commande extends Model
{
    use HasFactory;
    use AIdentifiantPublic;

    protected $fillable = [
        'numero_bon_commande',
        'num_facture_proforma',
        'date',
        'libelle',
        'montant',
        'statut',
        'validation',
        'livraison',
        'date_livraison',
        'archiver',
        'fournisseur_id',
        'soumise_par',
        'soumise_le',
        'validee_par',
        'validee_le',
    ];

    protected $casts = [
        'archiver' => 'boolean',
        'validation' => 'boolean',
        'livraison' => 'boolean',
    ];

    public function fournisseur()
    {
        return $this->belongsTo(Fournisseur::class);
    }

    // public function articles()
    // {
    //     return $this->belongsToMany(Article::class)
    //         ->withPivot('quantite', 'archiver')
    //         ->withTimestamps();
    // }

    public function articles()
    {
        return $this->hasMany(ArticleCommande::class);
    }

    // public function articles()
    // {
    //     return $this->belongsToMany(
    //         Article::class
    //     )

    //         ->withPivot([

    //             //'libelle',
    //             'quantite',

    //             'quantite_livree',

    //             'quantite_restante'

    //         ]);
    // }

    /** Lot C : journal des décisions (ajout seul). */
    public function historique()
    {
        return $this->hasMany(HistoriqueCommande::class)->orderBy('id');
    }

    public const STATUT_PREPARATION = 'En préparation';

    public const STATUT_PRETE = 'Prête pour validation';

    /**
     * C1 : commandes visibles par un utilisateur, filtre serveur commun à la
     * liste, au détail et aux exports.
     * - sans l'accès au module (Consultant) : commandes entièrement réceptionnées ;
     * - accès au module sans droit de préparation (Validateur commande) : jamais
     *   une commande « En préparation » (brouillon, ou retournée après rejet) ;
     * - préparation (Gestionnaire, SuperAdmin) : toutes.
     */
    public function scopeVisiblesPour($query, ?User $user)
    {
        if (! $user || ! \App\Autorisation\Capacites::autorise($user, 'acceder-commandes')) {
            return $query->where('livraison', 1);
        }

        if (! \App\Autorisation\Capacites::autorise($user, 'preparer-commandes')) {
            return $query->where('statut', '!=', self::STATUT_PREPARATION);
        }

        return $query;
    }

    public function estVisiblePar(?User $user): bool
    {
        return static::whereKey($this->getKey())->visiblesPour($user)->exists();
    }

    public const ONGLET_A_TRAITER = 'a_traiter';

    public const ONGLET_VALIDEES = 'validees';

    public const ONGLET_REJETEES = 'rejetees';

    public const ONGLET_PREPARATION = 'preparation';

    /**
     * Lot E4 : onglet de suivi, d'après la DERNIÈRE décision du Validateur
     * commande (les événements plus anciens restent dans le journal) :
     * - Validées : `validation` = 1, indicateur posé UNIQUEMENT par l'action
     *   de validation (CommandeController::valider, journalisée depuis le lot C) ;
     * - Rejetées : dernier événement du journal = rejet (commande revenue en
     *   préparation, pas encore resoumise) ;
     * - À traiter : soumise (« Prête pour validation »), sans décision ; une
     *   commande corrigée puis resoumise y revient ;
     * - Préparation : brouillon jamais soumis (visible des seuls préparateurs).
     * Chaque commande appartient à un seul onglet.
     *
     * $derniereAction : dernier événement du journal (sous-requête de la liste,
     * attribut derniere_action_journal) ; lu dans le journal s'il est absent.
     */
    public function ongletSuivi(): string
    {
        if ($this->validation) {
            return self::ONGLET_VALIDEES;
        }

        if ($this->statut === self::STATUT_PRETE) {
            return self::ONGLET_A_TRAITER;
        }

        $derniere = array_key_exists('derniere_action_journal', $this->getAttributes())
            ? $this->getAttribute('derniere_action_journal')
            : HistoriqueCommande::where('commande_id', $this->id)->orderByDesc('id')->value('action');

        return $derniere === \App\Commandes\JournalCommandes::REJET ? self::ONGLET_REJETEES : self::ONGLET_PREPARATION;
    }

    /** Lot E4 : commandes dont la dernière décision est un rejet non encore corrigé. */
    public function scopeRejeteeActuellement($query)
    {
        return $query->where('statut', self::STATUT_PREPARATION)
            ->where('validation', 0)
            ->whereExists(function ($q) {
                $q->selectRaw('1')->from('historique_commandes as h')
                    ->whereColumn('h.commande_id', 'commandes.id')
                    ->where('h.action', \App\Commandes\JournalCommandes::REJET)
                    ->whereRaw('h.id = (SELECT MAX(h2.id) FROM historique_commandes h2 WHERE h2.commande_id = commandes.id)');
            });
    }

    /** Q2 (décision validée) : en-tête et lignes modifiables seulement « En préparation ». */
    public function estModifiable(): bool
    {
        return $this->statut === self::STATUT_PREPARATION && ! $this->validation;
    }

    public function scopeActif($query)
    {
        return $query->where('archiver', 0);
    }

    public function getMontantUtiliseAttribute()
    {
        return $this->articles->sum(function ($ligne) {
            return $ligne->quantite * $ligne->prix_unitaire;
        });
    }

    public function getResteAttribute()
    {
        return $this->montant - $this->montant_utilise;
    }
}

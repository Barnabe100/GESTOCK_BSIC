<?php

namespace App\TableauxDeBord;

use App\Demandes\JournalDemandes;
use App\Models\Article;
use App\Models\Commande;
use App\Models\Demande;
use App\Models\HistoriqueDemande;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Règles de calcul communes aux tableaux de bord (dossier version 4). Chaque
 * méthode reçoit une requête DÉJÀ limitée au périmètre du profil, ou ne porte
 * que sur des données que l'espace appelant est autorisé à voir.
 */
final class Indicateurs
{
    public const CLOTUREE = 'Livrée - Demande clôturée';

    /** Nombre maximal de lignes d'une liste affichée sur un tableau de bord (« Voir tout » au-delà). */
    public const APERCU = 3;

    /** Six étapes du circuit des demandes (B6, F9, G3). */
    public const CIRCUIT = [
        'preparation' => ['statut' => 'En préparation', 'libelle' => 'En préparation'],
        'superieur' => ['statut' => 'En attente supérieur', 'libelle' => 'Supérieur'],
        'gestionnaire' => ['statut' => 'En attente gestionnaire', 'libelle' => 'Gestionnaire'],
        'validation_finale' => ['statut' => 'En attente validation finale', 'libelle' => 'Validation finale'],
        'livraison' => ['statut' => 'En attente livraison', 'libelle' => 'Livraison'],
        'reception' => ['statut' => 'En attente réception demandeur', 'libelle' => 'Réception'],
    ];

    /** Statuts « en cours de validation » (le statut historique d'accord du demandeur, Q8, est compté sans être détaillé). */
    public const EN_VALIDATION = ['En attente supérieur', 'En attente gestionnaire', 'En attente validation finale', 'En attente accord demandeur'];

    /** Compte des demandes NON ARCHIVÉES de chaque étape du circuit. */
    public static function circuit(Builder $demandesDuPerimetre): array
    {
        $comptes = (clone $demandesDuPerimetre)->where('archiver', 0)
            ->whereIn('statut', array_column(self::CIRCUIT, 'statut'))
            ->selectRaw('statut, COUNT(*) as total')->groupBy('statut')->pluck('total', 'statut');

        $resultat = [];
        foreach (self::CIRCUIT as $cle => $etape) {
            $resultat[$cle] = ['libelle' => $etape['libelle'], 'total' => (int) ($comptes[$etape['statut']] ?? 0)];
        }

        return $resultat;
    }

    /** Liste des demandes d'une étape du circuit (case cliquée), dans le périmètre. */
    public static function listeEtape(Builder $demandesDuPerimetre, ?string $etape, int $limite = self::APERCU): ?array
    {
        if ($etape === null || ! isset(self::CIRCUIT[$etape])) {
            return null;
        }

        $requete = (clone $demandesDuPerimetre)->where('archiver', 0)->where('statut', self::CIRCUIT[$etape]['statut']);
        $demandes = (clone $requete)->with(['user.agence', 'user.departement'])->orderBy('id')->take($limite)->get();

        return [
            'cle' => $etape,
            'total' => (clone $requete)->count(),
            'libelle' => self::CIRCUIT[$etape]['libelle'],
            'lignes' => $demandes->map(fn (Demande $d) => [
                'ulid' => $d->ulid,
                'numero' => $d->numero,
                'objet' => $d->objet,
                'demandeur' => self::nomCourt($d->user),
                'entite' => self::libelleEntite($d->user),
                'date' => $d->date,
            ])->all(),
        ];
    }

    /** Synthèse personnelle « Mes demandes » : demandes PERSONNELLES de l'utilisateur seulement. */
    public static function mesDemandes(User $u): array
    {
        $comptes = Demande::where('user_id', $u->id)->where('archiver', 0)
            ->selectRaw('statut, COUNT(*) as total')->groupBy('statut')->pluck('total', 'statut');

        return [
            'preparation' => (int) ($comptes['En préparation'] ?? 0),
            'validation' => (int) collect(self::EN_VALIDATION)->sum(fn ($s) => $comptes[$s] ?? 0),
            'reception' => (int) ($comptes['En attente réception demandeur'] ?? 0),
            'rejets' => Demande::where('user_id', $u->id)->where('archiver', 0)->where('statut', 'En préparation')
                ->where(fn ($q) => collect(JournalDemandes::REJETS)->each(fn ($a) => $q->orWhere(fn ($s) => $s->rejeteeActuellementPar($a))))
                ->count(),
        ];
    }

    /**
     * Q5 : montant des commandes VALIDÉES et NON ARCHIVÉES dont la validation
     * (`validee_le`) tombe dans l'année civile, et part déjà livrée (valeur
     * des quantités réceptionnées de ces commandes). À n'appeler que pour les
     * profils autorisés (SuperAdmin, Gestionnaire, ValidateurCommande).
     */
    public static function montantCommandesValidees(int $annee): array
    {
        $commandes = Commande::where('archiver', 0)->where('validation', 1)->whereYear('validee_le', $annee);

        $livre = DB::table('article_commande')
            ->whereIn('commande_id', (clone $commandes)->select('id'))
            ->where('archiver', 0)
            ->sum(DB::raw('(quantite - quantite_restante) * prix_unitaire'));

        return ['annee' => $annee, 'total' => (float) (clone $commandes)->sum('montant'), 'livre' => (float) $livre];
    }

    /** Q3 : articles actifs, déjà paramétrés, dont le stock disponible est au plus le seuil. */
    public static function articlesCritiques(): Builder
    {
        return Article::where('archiver', 0)->whereNotNull('parametre_le')->whereColumn('stock_disponible', '<=', 'stock_securite');
    }

    /** Q3 : articles actifs jamais paramétrés (Gestionnaire et SuperAdmin seulement). */
    public static function articlesAParametrer(): int
    {
        return Article::where('archiver', 0)->whereNull('parametre_le')->count();
    }

    /** Clôturées dans l'année civile (date de réception). */
    public static function clotureesAnnee(Builder $demandes, int $annee): int
    {
        return (clone $demandes)->where('archiver', 0)->where('statut', self::CLOTUREE)->whereYear('date_reception', $annee)->count();
    }

    /**
     * Demandes validées à une étape ce mois-ci (événements du journal).
     *
     * @param  Builder|null  $demandesDuPerimetre  null : toute l'organisation
     */
    public static function valideesCeMois(string $action, ?Builder $demandesDuPerimetre = null): int
    {
        $debut = now()->startOfMonth();

        return HistoriqueDemande::where('action', $action)
            ->where('created_at', '>=', $debut)
            ->when($demandesDuPerimetre, fn ($q) => $q->whereIn('demande_id', (clone $demandesDuPerimetre)->select('demandes.id')))
            ->distinct('demande_id')->count('demande_id');
    }

    /**
     * B3 et G5 : délai moyen de décision (jours ouvrés) des décisions prises
     * par l'utilisateur sur les 30 derniers jours, d'après le journal (fiable
     * depuis le 29/11/2026). Null si aucune décision mesurable.
     */
    public static function delaiMoyen(User $u, string $etape, array $actionsDecision): ?float
    {
        $departs = DelaisDemandes::ETAPES[$etape]['departs'];
        $decisions = HistoriqueDemande::where('effectue_par', $u->id)->whereIn('action', $actionsDecision)
            ->where('created_at', '>=', now()->subDays(30))->get();

        $delais = $decisions->map(function (HistoriqueDemande $decision) use ($departs) {
            $depart = HistoriqueDemande::where('demande_id', $decision->demande_id)->whereIn('action', $departs)
                ->where('id', '<', $decision->id)->max('created_at');

            return $depart ? JoursOuvres::ecoules(Carbon::parse($depart), Carbon::parse($decision->created_at)) : null;
        })->filter(fn ($j) => $j !== null);

        return $delais->isEmpty() ? null : round($delais->avg(), 1);
    }

    /** Dernières décisions prises par l'utilisateur (B7, G1). */
    public static function nombreDecisions(User $u, array $actions): int
    {
        return HistoriqueDemande::where('effectue_par', $u->id)->whereIn('action', $actions)->count();
    }

    public static function dernieresDecisions(User $u, array $actions, int $limite = self::APERCU): array
    {
        return HistoriqueDemande::with('demande')->where('effectue_par', $u->id)->whereIn('action', $actions)
            ->orderByDesc('created_at')->orderByDesc('id')->take($limite)->get()
            ->filter(fn (HistoriqueDemande $h) => $h->demande !== null)
            ->map(fn (HistoriqueDemande $h) => [
                'ulid' => $h->demande->ulid,
                'numero' => $h->demande->numero,
                'objet' => $h->demande->objet,
                'date' => Carbon::parse($h->created_at),
                'rejet' => $h->estUnRejet(),
                'libelle' => $h->estUnRejet() ? 'Rejetée' : 'Validée',
                'motif' => $h->motif,
            ])->values()->all();
    }

    /**
     * Entrées et sorties (SORTIE + REBUT) par mois sur une suite de mois,
     * toute l'organisation, filtres de catégorie et d'article facultatifs.
     *
     * @return array{mois: list<string>, entrees: list<int>, sorties: list<int>}
     */
    public static function mouvementsParMois(Carbon $premierMois, int $nombreDeMois, ?int $categorie = null, ?int $article = null): array
    {
        $debut = $premierMois->copy()->startOfMonth();
        $fin = $debut->copy()->addMonths($nombreDeMois)->subSecond();

        $lignes = self::mouvements($debut, $fin, $categorie, $article)
            ->selectRaw("DATE_FORMAT(mouvement_stocks.date_mouvement, '%Y-%m') as mois, mouvement_stocks.type, SUM(mouvement_stocks.quantite) as total")
            ->groupBy('mois', 'mouvement_stocks.type')->get();

        $resultat = ['mois' => [], 'entrees' => [], 'sorties' => []];
        for ($i = 0; $i < $nombreDeMois; $i++) {
            $cle = $debut->copy()->addMonths($i)->format('Y-m');
            $resultat['mois'][] = $cle;
            $resultat['entrees'][] = (int) $lignes->where('mois', $cle)->where('type', 'ENTREE')->sum('total');
            $resultat['sorties'][] = (int) $lignes->where('mois', $cle)->whereIn('type', ['SORTIE', 'REBUT'])->sum('total');
        }

        return $resultat;
    }

    /** Mouvements d'une période (dates incluses), filtres de catégorie et d'article facultatifs. */
    public static function mouvements(Carbon $debut, Carbon $fin, ?int $categorie = null, ?int $article = null)
    {
        return DB::table('mouvement_stocks')
            ->join('articles', 'articles.id', '=', 'mouvement_stocks.article_id')
            ->whereBetween('mouvement_stocks.date_mouvement', [$debut->copy()->startOfDay(), $fin->copy()->endOfDay()])
            ->when($categorie, fn ($q) => $q->where('articles.categorie_id', $categorie))
            ->when($article, fn ($q) => $q->where('mouvement_stocks.article_id', $article));
    }

    /** Nom court affiché (initiale du prénom et nom). */
    public static function nomCourt(?User $u): string
    {
        if (! $u) {
            return '—';
        }

        $prenom = trim((string) $u->prenom);

        return trim(($prenom !== '' ? mb_strtoupper(mb_substr($prenom, 0, 1)).'. ' : '').$u->name);
    }

    /** Entité de rattachement lisible (département au siège, agence sinon). */
    public static function libelleEntite(?User $u): string
    {
        if (! $u) {
            return '—';
        }

        if ($u->estAuSiege()) {
            return ($u->departement->nom ?? 'Département').' (siège)';
        }

        return $u->agence->nom ?? '—';
    }

    /** Libellé de mois court : « nov. 26 ». */
    public static function libelleMois(string $anneeMois): string
    {
        $noms = ['janv.', 'févr.', 'mars', 'avr.', 'mai', 'juin', 'juil.', 'août', 'sept.', 'oct.', 'nov.', 'déc.'];
        [$annee, $mois] = array_map('intval', explode('-', $anneeMois));

        return $noms[$mois - 1].' '.substr((string) $annee, 2);
    }

    /** Libellé de mois complet : « novembre 2026 ». */
    public static function moisEnCours(): string
    {
        $noms = ['janvier', 'février', 'mars', 'avril', 'mai', 'juin', 'juillet', 'août', 'septembre', 'octobre', 'novembre', 'décembre'];

        return $noms[now()->month - 1].' '.now()->year;
    }

    /** Liste d'éléments sans doublon de clés (aide de présentation). */
    public static function enListe(Collection $c): array
    {
        return $c->values()->all();
    }
}

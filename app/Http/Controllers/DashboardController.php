<?php

namespace App\Http\Controllers;

use Illuminate\Support\Facades\DB;
use App\Models\User;
use App\Models\Article;
use App\Models\Commande;
use App\Models\Demande;
use App\Autorisation\Capacites;

class DashboardController extends Controller
{


    public const MESSAGE_SANS_ROLE = 'Aucun rôle n’est attribué à votre compte : le tableau de bord n’est pas accessible. Contactez votre administrateur.';

    /**
     * E10 (décision validée) : le tableau de bord dépend des droits, côté
     * serveur ; les données non autorisées ne sont ni calculées ni transmises.
     * - compte sans rôle : aucun tableau de bord métier (renvoi vers son profil) ;
     * - rôles du tableau global (inchangés) : statistiques de l'organisation ;
     * - Consultant : tableau de consultation, limité à ses droits ;
     * - Demandeur seul : page d'accueil (inchangé).
     */
    public function index()
    {
        $user = auth()->user();

        if ($user->getRoleNames()->isEmpty()) {
            return redirect()->route('mon.profil')->with('error', self::MESSAGE_SANS_ROLE);
        }

        if (Capacites::autorise($user, 'voir-tableau-de-bord-global')) {
            return $this->tableauGlobal();
        }

        if (Capacites::autorise($user, 'voir-tableau-de-bord-consultation')) {
            return $this->tableauConsultation($user);
        }

        return view('accueil');
    }

    /**
     * Consultant : demandes de SON entité (N01) ; commandes réceptionnées,
     * stock critique (organisation, A1 et A2). Ni montant des commandes, ni
     * nombre d'utilisateurs.
     */
    private function tableauConsultation(User $user)
    {
        $demandesEntite = fn () => Demande::where('archiver', 0)
            ->whereHas('user', fn ($q) => User::filtrerMemeEntite($q, $user));

        $totalDemandes = $demandesEntite()->where('statut', 'Livrée - Demande clôturée')->count();
        $dernieresDemandes = $demandesEntite()->where('statut', 'Livrée - Demande clôturée')->latest()->take(5)->get();

        $totalCommandes = Commande::where('archiver', 0)->where('livraison', 1)->count();
        $dernieresCommandes = Commande::where('archiver', 0)->where('livraison', 1)->latest()->take(5)->get();

        $stockCritique = $this->articlesCritiques()->count();
        $articlesCritiques = $this->articlesCritiques()->latest()->take(5)->get();

        $topArticles = $this->topArticles($demandesEntite()->select('id'));

        // Fiabilité : année en cours seulement (les graphiques sont mensuels).
        $demandesParMois = $this->parMoisAnneeEnCours($demandesEntite());

        $commandesParMois = $this->parMoisAnneeEnCours(Commande::where('archiver', 0)->where('livraison', 1));

        return view('dashboard', compact(
            'totalDemandes',
            'totalCommandes',
            'stockCritique',
            'dernieresDemandes',
            'dernieresCommandes',
            'articlesCritiques',
            'topArticles',
            'demandesParMois',
            'commandesParMois'
        ));
    }

    /** Tableau de bord global : contenu inchangé. */
    private function tableauGlobal()
    {
        // 🔹 statistiques
        $totalUsers = User::count();

        //$totalDemandes = Demande::where('archiver', 0)->count();

        $totalDemandes = Demande::where('archiver', 0)
            ->where('statut', 'Livrée - Demande clôturée')
            ->count();

        $totalCommandes = Commande::where('archiver', 0)
            ->where('livraison', 1)
            ->count();

        //$totalCommandes = Commande::where('archiver', 0)->count();

        $stockCritique = $this->articlesCritiques()->count();

        // 🔹 dernières demandes
        $dernieresDemandes = Demande::where('archiver', 0)
            ->where('statut', 'Livrée - Demande clôturée')
            ->latest()
            ->take(5)
            ->get();

        // 🔹 dernières commandes
        $dernieresCommandes = Commande::where('archiver', 0)
            ->where('livraison', 1)
            ->latest()
            ->take(5)
            ->get();

        // 🔹 articles critiques
        $articlesCritiques = $this->articlesCritiques()
            ->latest()
            ->take(5)
            ->get();

        // 🔹 Montant total commande 
        // Fiabilité : les commandes archivées (supprimées logiquement) sont exclues.
        $totalMontantCommandes = Commande::where('archiver', 0)->sum('montant');

        // 🔹 Top articles demandés
        $topArticles = $this->topArticles(Demande::where('archiver', 0)->select('id'));

        // 🔹 Demandes par mois
        $demandesParMois = $this->parMoisAnneeEnCours(Demande::where('archiver', 0));

        // 🔹 Commandes par mois
        $commandesParMois = $this->parMoisAnneeEnCours(Commande::where('archiver', 0));

        return view('dashboard', compact(
            'totalUsers',
            'totalDemandes',
            'totalCommandes',
            'stockCritique',
            'dernieresDemandes',
            'dernieresCommandes',
            'articlesCritiques',
            'totalMontantCommandes',
            'topArticles',
            'demandesParMois',
            'commandesParMois'
        ));
    }

    /**
     * Fiabilité des indicateurs (présentation inchangée).
     *
     * Stock critique : articles NON ARCHIVÉS dont le stock disponible est
     * inférieur ou égal au stock de sécurité (les articles archivés ne sont plus
     * gérés et faussaient le compteur et la liste).
     */
    private function articlesCritiques()
    {
        return Article::where('archiver', 0)->whereColumn('stock_disponible', '<=', 'stock_securite');
    }

    /**
     * Articles les plus demandés : quantités demandées des lignes non archivées
     * de demandes non archivées ($demandes : sous-requête d'identifiants),
     * regroupées par ARTICLE (deux articles de même libellé ne sont plus
     * additionnés).
     */
    private function topArticles($demandes)
    {
        return DB::table('article_demande')
            ->join('articles', 'articles.id', '=', 'article_demande.article_id')
            ->whereIn('article_demande.demande_id', $demandes)
            ->where('article_demande.archiver', 0)
            ->select('articles.libelle', DB::raw('SUM(article_demande.quantite) as total'))
            ->groupBy('articles.id', 'articles.libelle')
            ->orderByDesc('total')
            ->take(5)
            ->get();
    }

    /**
     * Répartition mensuelle de l'année en cours. Auparavant, les mois de toutes
     * les années étaient additionnés (janvier 2025 + janvier 2026…).
     */
    private function parMoisAnneeEnCours($requete)
    {
        return $requete->whereYear('date', now()->year)
            ->select(DB::raw('MONTH(date) as mois'), DB::raw('COUNT(*) as total'))
            ->groupBy('mois')
            ->orderBy('mois')
            ->pluck('total', 'mois');
    }
}

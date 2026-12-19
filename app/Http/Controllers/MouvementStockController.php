<?php

namespace App\Http\Controllers;

use App\Models\Article;
use App\Models\MouvementStock;
use Illuminate\Http\Request;

/**
 * Journal des mouvements de stock (consultation : Gestionnaire, SuperAdmin,
 * Consultant via consulter-mouvements).
 *
 * F-04 (E1) : le journal n'est plus chargé entièrement. Pagination côté
 * serveur (50 lignes) et filtres (article, type, période), conservés dans
 * les liens de pagination. Aucun mouvement n'est masqué : tous restent
 * accessibles page après page (A3, consultation transverse).
 */
class MouvementStockController extends Controller
{
    public const PAR_PAGE = 50;

    public const TYPES = ['ENTREE' => 'Entrée', 'SORTIE' => 'Sortie', 'REBUT' => 'Rebut', 'AJUSTEMENT' => 'Ajustement'];

    public function index(Request $request)
    {
        $filtres = $request->validate([
            'article_id' => ['nullable', 'integer'],
            'type' => ['nullable', 'in:'.implode(',', array_keys(self::TYPES))],
            'du' => ['nullable', 'date'],
            'au' => ['nullable', 'date', 'after_or_equal:du'],
        ]);

        $mouvements = MouvementStock::with('article', 'user')
            ->when($filtres['article_id'] ?? null, fn ($q, $id) => $q->where('article_id', $id))
            ->when($filtres['type'] ?? null, fn ($q, $type) => $q->where('type', $type))
            ->when($filtres['du'] ?? null, fn ($q, $du) => $q->whereDate('date_mouvement', '>=', $du))
            ->when($filtres['au'] ?? null, fn ($q, $au) => $q->whereDate('date_mouvement', '<=', $au))
            ->orderByDesc('date_mouvement')
            ->orderByDesc('id')
            ->paginate(self::PAR_PAGE)
            ->withQueryString();

        $articles = Article::orderBy('libelle')->get(['id', 'libelle']);

        return view('mouvements.index', [
            'mouvements' => $mouvements,
            'articles' => $articles,
            'types' => self::TYPES,
            'filtres' => $filtres,
        ]);
    }
}

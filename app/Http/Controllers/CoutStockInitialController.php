<?php

namespace App\Http\Controllers;

use App\Models\Article;
use App\Stock\CoutStockInitial;
use Illuminate\Http\Request;

/**
 * R-03 : correction exceptionnelle (ou régularisation) du coût du stock
 * initial. Permission `corriger-cout-stock-initial` (route et service), motif
 * obligatoire, journal des corrections.
 */
class CoutStockInitialController extends Controller
{
    public function corriger(Request $request, Article $article)
    {
        $donnees = $request->validate([
            'cout_stock_initial' => 'nullable|numeric|min:0',
            'motif' => 'required|string|min:'.CoutStockInitial::MOTIF_MINIMUM.'|max:2000',
        ], [
            'motif.required' => 'Le motif de la correction est obligatoire.',
            'motif.min' => 'Le motif doit comporter au moins '.CoutStockInitial::MOTIF_MINIMUM.' caractères.',
            'cout_stock_initial.numeric' => 'Le coût saisi est invalide.',
            'cout_stock_initial.min' => 'Le coût ne peut pas être négatif.',
        ]);

        CoutStockInitial::corriger(
            $article,
            $donnees['cout_stock_initial'] === null ? null : (float) $donnees['cout_stock_initial'],
            $donnees['motif'],
            $request->user(),
            'ecran'
        );

        return redirect()->route('articles.show', $article->id)
            ->with('success', 'Coût du stock initial corrigé ; la correction est enregistrée dans le journal.');
    }

    /** Régularisation tracée d'un stock initial négatif (décision d'audit). */
    public function regulariserStockInitial(Request $request, Article $article)
    {
        $donnees = $request->validate([
            'stock_initial' => 'required|integer|min:0',
            'motif' => 'required|string|min:'.CoutStockInitial::MOTIF_MINIMUM.'|max:2000',
        ], [
            'stock_initial.required' => 'Le nouveau stock initial est obligatoire.',
            'stock_initial.integer' => 'Le stock initial doit être un nombre entier.',
            'stock_initial.min' => 'Le stock initial ne peut pas être négatif.',
            'motif.required' => 'Le motif de la régularisation est obligatoire.',
            'motif.min' => 'Le motif doit comporter au moins '.CoutStockInitial::MOTIF_MINIMUM.' caractères.',
        ]);

        \App\Stock\RegularisationStockInitial::regulariser($article, (int) $donnees['stock_initial'], $donnees['motif'], $request->user(), 'ecran');

        return redirect()->route('articles.show', $article->id)
            ->with('success', 'Stock initial régularisé ; la régularisation est enregistrée dans le journal.');
    }
}

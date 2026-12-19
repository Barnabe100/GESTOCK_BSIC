<?php

namespace App\Http\Controllers;

use App\Models\Categorie;
use Illuminate\Http\Request;
use App\Exports\CategoriesExport;
use Maatwebsite\Excel\Facades\Excel;

class CategorieController extends Controller
{
    public function index()
    {
        $categories = Categorie::where('archiver', 0)
            ->latest()->get();
        return view('categories.index', compact('categories'))
            ->with('success', 'Catégorie créée avec succès 👍');
    }

    public function create()
    {
        return view('categories.create');
    }

    /**
     * Lot F : aucun code n'est demandé, généré ni écrit (colonne facultative ;
     * les anciens codes restent en base, inchangés, et ne sont plus affichés).
     */
    public function store(Request $request)
    {
        $request->validate([
            'libelle' => 'required',
            'description' => 'nullable',
        ]);

        Categorie::create([
            'libelle' => $request->libelle,
            'description' => $request->description,
        ]);

        return redirect()->route('categories.index')
            ->with('success', 'Catégorie créée avec succès');
    }

    public function show($id)
    {
        $categorie = Categorie::findOrFail($id);
        return view('categories.show', compact('categorie'));
    }

    public function edit($id)
    {
        $categorie = Categorie::findOrFail($id);
        return view('categories.edit', compact('categorie'));
    }

    /** Lot F : la modification ne touche jamais au code (même transmis). */
    public function update(Request $request, $id)
    {
        $request->validate([
            'libelle' => 'required',
            'description' => 'nullable',
        ]);

        $categorie = Categorie::findOrFail($id);

        // L1 (M-05, A-28) : modification journalisée (valeurs avant / après).

        $avantModification = $categorie->only(['libelle', 'description']);

        $categorie->update([
            'libelle' => $request->libelle,
            'description' => $request->description,
        ]);

        app(\App\Parametrage\JournalReferentiels::class)->consignerModification($categorie, 'categorie', $avantModification, ['libelle', 'description']);

        return redirect()->route('categories.index')
            ->with('success', 'Catégorie modifiée avec succès');
    }

    public function destroy(\Illuminate\Http\Request $request, $id)
    {
        $categorie = Categorie::findOrFail($id);

        // M-04 : refus si des articles actifs y sont rattachés ; journalisé.
        try {
            app(\App\Parametrage\ArchivageReferentiels::class)->archiverCategorie($categorie, $request->input('motif_archivage'), auth()->user());
        } catch (\App\Parametrage\RefusArchivage $e) {
            return back()->with('error', $e->getMessage());
        }

        return redirect()->route('categories.index')
            ->with('success', 'Catégorie archivée avec succès');
    }

    //Export Excel
    public function exportExcel()
    {
        return Excel::download(
            new CategoriesExport,
            'categories.xlsx'
        );
    }

    //Export CSV
    public function exportCsv()
    {
        return Excel::download(
            new CategoriesExport,
            'categories.csv'
        );
    }
}

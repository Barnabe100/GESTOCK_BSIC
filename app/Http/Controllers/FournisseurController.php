<?php

namespace App\Http\Controllers;

use App\Models\Fournisseur;
use Illuminate\Http\Request;
use App\Exports\FournisseursExport;
use Maatwebsite\Excel\Facades\Excel;

class FournisseurController extends Controller
{
    public function index()
    {
        $fournisseurs = Fournisseur::where('archiver', 0)
            ->latest()
            ->get();
        return view('fournisseurs.index', compact('fournisseurs'));
    }

    public function create()
    {
        return view('fournisseurs.create');
    }

    /**
     * Lot G : aucun code fournisseur n'est demandé, généré ni écrit (colonne
     * facultative ; les anciens codes restent en base, inchangés, et ne sont
     * plus affichés), comme pour les catégories et les services (lot F).
     */
    public function store(Request $request)
    {
        $request->validate([
            'nom' => 'required',
        ]);

        Fournisseur::create([
            'nom' => $request->nom,
            'telephone' => $request->telephone,
            'email' => $request->email,
            'adresse' => $request->adresse,
        ]);

        return redirect()->route('fournisseurs.index')
            ->with('success', 'Fournisseur créé');
    }

    public function edit($id)
    {
        $fournisseur = Fournisseur::findOrFail($id);
        return view('fournisseurs.edit', compact('fournisseur'));
    }

    public function update(Request $request, $id)
    {
        $fournisseur = Fournisseur::findOrFail($id);

        // Lot G : mêmes champs et même contrôle que la création ; le code n'est
        // jamais touché (même transmis) et l'archivage reste réservé à destroy.
        // Auparavant, toute la requête était enregistrée telle quelle.
        $request->validate([
            'nom' => 'required',
        ]);

        $fournisseur->update([
            'nom' => $request->nom,
            'telephone' => $request->telephone,
            'email' => $request->email,
            'adresse' => $request->adresse,
        ]);

        return redirect()->route('fournisseurs.index')
            ->with('success', 'Fournisseur modifié');
    }

    public function show($id)
    {
        $fournisseur = Fournisseur::findOrFail($id);
        return view('fournisseurs.show', compact('fournisseur'));
    }

    public function destroy($id)
    {
        Fournisseur::findOrFail($id)->update([
            'archiver' => 1
        ]);

        return redirect()->route('fournisseurs.index')
            ->with('success', 'Fournisseur archivé');
    }

    //Export Excel
    public function exportExcel()
    {
        return Excel::download(
            new FournisseursExport,
            'fournisseurs.xlsx'
        );
    }

    //Export CSV
    public function exportCsv()
    {
        return Excel::download(
            new FournisseursExport,
            'fournisseurs.csv'
        );
    }
}

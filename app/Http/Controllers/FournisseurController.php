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
    /**
     * Refonte des formulaires : seul le nom est obligatoire (règle existante) ;
     * les autres champs restent facultatifs, avec un contrôle de format
     * (adresse e-mail valide, longueur des colonnes).
     */
    public const REGLES = [
        'nom' => ['required', 'max:255'],
        'email' => ['nullable', 'email', 'max:255'],
        'telephone' => ['nullable', 'max:255'],
        'adresse' => ['nullable', 'max:255'],
    ];

    public const MESSAGES = [
        'nom.required' => 'Le nom du fournisseur est obligatoire.',
        'nom.max' => 'Le nom ne peut pas dépasser 255 caractères.',
        'email.email' => 'L’adresse e-mail n’est pas valide.',
        'email.max' => 'L’adresse e-mail ne peut pas dépasser 255 caractères.',
        'telephone.max' => 'Le téléphone ne peut pas dépasser 255 caractères.',
        'adresse.max' => 'L’adresse ne peut pas dépasser 255 caractères.',
    ];

    public function store(Request $request)
    {
        $request->validate(self::REGLES, self::MESSAGES);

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
        $request->validate(self::REGLES, self::MESSAGES);

        // L1 (M-05, A-28) : modification journalisée (valeurs avant / après).

        $avantModification = $fournisseur->only(['nom', 'adresse', 'telephone', 'email']);

        $fournisseur->update([
            'nom' => $request->nom,
            'telephone' => $request->telephone,
            'email' => $request->email,
            'adresse' => $request->adresse,
        ]);

        app(\App\Parametrage\JournalReferentiels::class)->consignerModification($fournisseur, 'fournisseur', $avantModification, ['nom', 'adresse', 'telephone', 'email']);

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
        $fournisseur = Fournisseur::findOrFail($id);
        if (! $fournisseur->archiver) {
            $fournisseur->forceFill(['archiver' => 1])->save();
            // L1 (A-28) : archivage journalisé.
            app(\App\Parametrage\JournalReferentiels::class)->consigner($fournisseur, 'fournisseur', 'archivage', ['archiver' => 0], ['archiver' => 1]);
        }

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

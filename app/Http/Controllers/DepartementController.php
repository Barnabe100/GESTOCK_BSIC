<?php

namespace App\Http\Controllers;

use App\Models\Departement;
use App\Models\Agence;
use Illuminate\Http\Request;
use App\Exports\DepartementsExport;
use Maatwebsite\Excel\Facades\Excel;

class DepartementController extends Controller
{
    /**
     * Anomalie B : GET /departements/{id}/services (appel AJAX des formulaires
     * d'organisation, partials/public/scripts.blade.php). La route existait mais
     * appelait cette méthode, absente : erreur 500.
     *
     * Services du département, triés par nom ; seuls l'identifiant et le nom
     * sont transmis (même périmètre que /services/par-departement/{id} :
     * utilisateurs authentifiés). Département inexistant : 404.
     */
    public function services($id)
    {
        $departement = Departement::findOrFail($id);

        return $departement->services()->orderBy('nom')->get(['id', 'nom']);
    }

    public function index()
    {
        //$departements = Departement::all();
        $departements = Departement::where('archiver', 0)
            ->latest()
            ->get();
        // Lot J : départements archivés, consultables et réactivables.
        $archives = Departement::with('agence')->where('archiver', 1)->orderBy('nom')->get();

        return view('departements.index', compact('departements', 'archives'));
    }

    public function create()
    {
        $agences = Agence::all();
        return view('departements.create', compact('agences'));
    }

    /** Refonte des formulaires : messages de validation en français. */
    public const MESSAGES = [
        'code.required' => 'Le code est obligatoire.',
        'code.max' => 'Le code ne peut pas dépasser 255 caractères.',
        'code.unique' => 'Ce code est déjà utilisé par un autre département.',
        'nom.required' => 'Le nom est obligatoire.',
        'nom.max' => 'Le nom ne peut pas dépasser 255 caractères.',
        'agence_id.required' => 'Veuillez sélectionner une agence.',
        'agence_id.exists' => 'L’agence sélectionnée est introuvable.',
    ];

    public function store(Request $request)
    {
        $request->validate([
            'code' => ['required', 'max:255', \Illuminate\Validation\Rule::unique('departements', 'code')],
            'nom' => ['required', 'max:255'],
            'agence_id' => 'required|exists:agences,id',
        ], self::MESSAGES);

        Departement::create([
            'code' => $request->code,
            'nom' => $request->nom,
            'agence_id' => $request->agence_id,
        ]);

        return redirect()->route('departements.index')
            ->with('success', 'Département créé avec succès');
    }

    public function show($id)
    {
        $departement = Departement::findOrFail($id);
        return view('departements.show', compact('departement'));
    }

    public function edit($id)
    {
        $departement = Departement::findOrFail($id);
        $agences = Agence::all();
        return view('departements.edit', compact('departement', 'agences'));
    }

    public function update(Request $request, $id)
    {
        // Refonte des formulaires : code unique hors le département lui-même
        // (un doublon provoquait une erreur technique de la base).
        $request->validate([
            'code' => ['required', 'max:255', \Illuminate\Validation\Rule::unique('departements', 'code')->ignore((int) $id)],
            'nom' => ['required', 'max:255'],
            'agence_id' => 'required|exists:agences,id',
        ], self::MESSAGES);

        $departement = Departement::findOrFail($id);

        // L1 (M-05, A-28) : modification journalisée (valeurs avant / après).

        $avantModification = $departement->only(['nom', 'agence_id']);

        $departement->update([
            'code' => $request->code,
            'nom' => $request->nom,
            'agence_id' => $request->agence_id,
        ]);

        app(\App\Parametrage\JournalReferentiels::class)->consignerModification($departement, 'departement', $avantModification, ['nom', 'agence_id']);

        return redirect()->route('departements.index')
            ->with('success', 'Département modifié avec succès');
    }

    /**
     * Lot J (E-03, A-22) : archivage contrôlé (plus aucune suppression
     * physique) ; refus motivé tant que le département est engagé.
     */
    public function destroy(\Illuminate\Http\Request $request, $id)
    {
        $departement = Departement::findOrFail($id);

        try {
            app(\App\Parametrage\ArchivageReferentiels::class)->archiverDepartement($departement, $request->input('motif_archivage'), auth()->user());
        } catch (\App\Parametrage\RefusArchivage $e) {
            return back()->with('error', $e->getMessage());
        }

        return redirect()->route('departements.index')
            ->with('success', 'Département archivé avec succès');
    }

    /** Lot J (A-22) : réactivation d'un département archivé (gerer-departement). */
    public function reactiver($id)
    {
        $departement = Departement::findOrFail($id);

        try {
            app(\App\Parametrage\ArchivageReferentiels::class)->reactiverDepartement($departement, auth()->user());
        } catch (\App\Parametrage\RefusArchivage $e) {
            return back()->with('error', $e->getMessage());
        }

        return redirect()->route('departements.index')->with('success', 'Département réactivé avec succès');
    }

    //Export Excel
    public function exportExcel()
    {
        return Excel::download(
            new DepartementsExport,
            'departements.xlsx'
        );
    }

    //Export CSV
    public function exportCsv()
    {
        return Excel::download(
            new DepartementsExport,
            'departements.csv'
        );
    }
}

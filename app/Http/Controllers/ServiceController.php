<?php

namespace App\Http\Controllers;

use App\Models\Service;
use App\Models\Departement;
use Illuminate\Http\Request;
use App\Exports\ServicesExport;
use Maatwebsite\Excel\Facades\Excel;

class ServiceController extends Controller
{
    public function index()
    {
        //$services = Service::with('departement')->get();
        $services = Service::where('archiver', 0)
            ->latest()
            ->get();
        // Lot J : services archivés, consultables et réactivables.
        $archives = Service::with('departement')->where('archiver', 1)->orderBy('nom')->get();

        return view('services.index', compact('services', 'archives'));
    }

    public function create()
    {
        $departements = Departement::all();
        return view('services.create', compact('departements'));
    }

    /**
     * Lot F : aucun code n'est demandé, généré ni écrit (colonne facultative ;
     * les anciens codes restent en base, inchangés, et ne sont plus affichés).
     */
    public function store(Request $request)
    {
        $request->validate([
            'nom' => 'required',
            'departement_id' => 'required|exists:departements,id',
        ]);

        Service::create([
            'nom' => $request->nom,
            'localisation' => $request->localisation,
            'departement_id' => $request->departement_id,
        ]);

        return redirect()->route('services.index')
            ->with('success', 'Service créé avec succès');
    }

    public function show($id)
    {
        $service = Service::with('departement')->findOrFail($id);
        return view('services.show', compact('service'));
    }

    public function edit($id)
    {
        $service = Service::findOrFail($id);
        $departements = Departement::all();

        return view('services.edit', compact('service', 'departements'));
    }

    /** Lot F : la modification ne touche jamais au code (même transmis). */
    public function update(Request $request, $id)
    {
        $request->validate([
            'nom' => 'required',
            'departement_id' => 'required|exists:departements,id',
        ]);

        $service = Service::findOrFail($id);

        // L1 (M-05, A-28) : modification journalisée (valeurs avant / après).

        $avantModification = $service->only(['nom', 'departement_id', 'localisation']);

        $service->update([
            'nom' => $request->nom,
            'localisation' => $request->localisation,
            'departement_id' => $request->departement_id,
        ]);

        app(\App\Parametrage\JournalReferentiels::class)->consignerModification($service, 'service', $avantModification, ['nom', 'departement_id', 'localisation']);

        return redirect()->route('services.index')
            ->with('success', 'Service modifié avec succès');
    }

    /**
     * Lot J (E-03, A-22) : archivage contrôlé (plus aucune suppression
     * physique) ; refus motivé tant que des comptes actifs y sont rattachés.
     */
    public function destroy(\Illuminate\Http\Request $request, $id)
    {
        $service = Service::findOrFail($id);

        try {
            app(\App\Parametrage\ArchivageReferentiels::class)->archiverService($service, $request->input('motif_archivage'), auth()->user());
        } catch (\App\Parametrage\RefusArchivage $e) {
            return back()->with('error', $e->getMessage());
        }

        return redirect()->route('services.index')
            ->with('success', 'Service archivé avec succès');
    }

    /** Lot J (A-22) : réactivation d'un service archivé (gerer-service). */
    public function reactiver($id)
    {
        $service = Service::findOrFail($id);

        try {
            app(\App\Parametrage\ArchivageReferentiels::class)->reactiverService($service, auth()->user());
        } catch (\App\Parametrage\RefusArchivage $e) {
            return back()->with('error', $e->getMessage());
        }

        return redirect()->route('services.index')->with('success', 'Service réactivé avec succès');
    }

    //Export Excel
    public function exportExcel()
    {
        return Excel::download(
            new ServicesExport,
            'services.xlsx'
        );
    }

    //Export CSV
    public function exportCsv()
    {
        return Excel::download(
            new ServicesExport,
            'services.csv'
        );
    }

    public function services($id)
    {
        return Service::where(
            'departement_id',
            $id
        )->get();
    }
}

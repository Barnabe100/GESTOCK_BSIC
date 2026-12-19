<?php

namespace App\Http\Controllers;

use App\Models\CalendrierJoursFeries;
use App\Models\HistoriqueJourFerie;
use App\Models\JourFerie;
use App\Parametrage\GestionJoursFeries;
use Illuminate\Http\Request;

/**
 * Lot JF : écran de paramétrage des jours fériés. Accès réservé à la
 * capacité gerer-jours-feries (Admin et SuperAdmin, JF-1), vérifiée par le
 * middleware des routes ; toutes les règles sont appliquées par
 * GestionJoursFeries.
 */
class JourFerieController extends Controller
{
    public function __construct(private GestionJoursFeries $gestion)
    {
    }

    public function index(Request $request)
    {
        $annees = JourFerie::selectRaw('YEAR(date) AS annee')->distinct()->pluck('annee')
            ->merge(CalendrierJoursFeries::pluck('annee'))
            ->push((int) now()->format('Y'))
            ->map(fn ($a) => (int) $a)->unique()->sortDesc()->values();
        $annee = (int) $request->query('annee', now()->format('Y'));
        if (! $annees->contains($annee)) {
            $annee = (int) now()->format('Y');
        }

        return view('jours-feries.index', [
            'annees' => $annees,
            'annee' => $annee,
            'complet' => (bool) CalendrierJoursFeries::where('annee', $annee)->value('complet'),
            'jours' => JourFerie::whereYear('date', $annee)->orderBy('date')->get(),
            'historique' => HistoriqueJourFerie::with('auteur')->where('annee', $annee)->latest('id')->limit(30)->get(),
        ]);
    }

    public function create()
    {
        return view('jours-feries.create');
    }

    public function store(Request $request)
    {
        $jour = $this->gestion->creer($request->user(), (string) $request->input('date'), (string) $request->input('libelle'), $request->input('motif'));

        return $this->retour($jour, 'Jour férié enregistré.', [$jour->date->format('Y-m-d')]);
    }

    public function edit(JourFerie $jourFerie)
    {
        return view('jours-feries.edit', ['jour' => $jourFerie]);
    }

    public function update(Request $request, JourFerie $jourFerie)
    {
        $ancienne = $jourFerie->date->format('Y-m-d');
        $jour = $this->gestion->modifier($jourFerie, $request->user(), (string) $request->input('date'), (string) $request->input('libelle'), $request->input('motif'));

        return $this->retour($jour, 'Jour férié modifié.', [$ancienne, $jour->date->format('Y-m-d')]);
    }

    public function desactiver(Request $request, JourFerie $jourFerie)
    {
        $jour = $this->gestion->desactiver($jourFerie, $request->user(), $request->input('motif'));

        return $this->retour($jour, 'Jour férié désactivé : il est conservé, mais n’est plus exclu des délais.', [$jour->date->format('Y-m-d')]);
    }

    /** Arbitrage du 19/12/2026 : réactivation motivée du même enregistrement. */
    public function reactiver(Request $request, JourFerie $jourFerie)
    {
        $jour = $this->gestion->reactiver($jourFerie, $request->user(), $request->input('motif'));

        return $this->retour($jour, 'Jour férié réactivé : il est de nouveau exclu des délais.', [$jour->date->format('Y-m-d')]);
    }

    public function annee(Request $request, int $annee)
    {
        $this->gestion->definirAnneeComplete($annee, $request->boolean('complet'), $request->user(), $request->input('motif'));

        return redirect()->route('jours-feries.index', ['annee' => $annee])
            ->with('success', $request->boolean('complet') ? "Année {$annee} déclarée complète." : "Année {$annee} déclarée incomplète.");
    }

    /** JF-3 : une opération sur une date passée est signalée (indicateurs recalculés à l'affichage). */
    private function retour(JourFerie $jour, string $message, array $dates)
    {
        $reponse = redirect()->route('jours-feries.index', ['annee' => $jour->date->format('Y')])->with('success', $message);

        return GestionJoursFeries::portePasse($dates) ? $reponse->with('warning', GestionJoursFeries::AVERTISSEMENT_DATE_PASSEE) : $reponse;
    }
}

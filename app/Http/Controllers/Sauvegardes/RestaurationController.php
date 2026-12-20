<?php

namespace App\Http\Controllers\Sauvegardes;

use App\Http\Controllers\Controller;
use App\Models\HistoriqueSauvegarde;
use App\Models\Restauration;
use App\Models\RestaurationDemande;
use App\Models\Sauvegarde;
use App\Sauvegardes\RestaurationBase;
use App\Sauvegardes\SauvegardeException;
use Illuminate\Http\Request;

/**
 * Restaurations : demande (exploitant), décision par une personne distincte
 * (approbateur), exécution par le planificateur dans une base NEUVE
 * `gestok_restauration_*`. Le web n'exécute aucune instruction de restauration.
 */
class RestaurationController extends Controller
{
    public function index()
    {
        return view('sauvegardes.restaurations.index', [
            'demandes' => RestaurationDemande::with('sauvegarde', 'demandeur', 'approbateur')->orderByDesc('id')->paginate(20, ['*'], 'demandes'),
            'essais' => Restauration::with('sauvegarde')->where('type', Restauration::ESSAI)->orderByDesc('id')->limit(10)->get(),
        ]);
    }

    public function create(Request $request)
    {
        $sauvegardes = Sauvegarde::where('statut', Sauvegarde::VERIFIEE)->orderByDesc('terminee_le')->get();
        if ($sauvegardes->isEmpty()) {
            return redirect()->route('sauvegardes.restaurations.index')->with('error', 'Aucune sauvegarde vérifiée : restauration impossible.');
        }

        return view('sauvegardes.restaurations.create', [
            'sauvegardes' => $sauvegardes,
            'choisie' => (string) $request->query('sauvegarde', ''),
        ]);
    }

    public function store(Request $request, RestaurationBase $restauration)
    {
        $donnees = $request->validate([
            'sauvegarde' => ['required', 'string', 'exists:sauvegardes,ulid'],
            'suffixe' => ['required', 'string', 'max:44', 'regex:'.RestaurationBase::MOTIF_SUFFIXE],
            'motif' => ['required', 'string', 'max:1000'],
            'reconstituer_declencheurs' => ['nullable', 'boolean'],
        ], [
            'sauvegarde.required' => 'Choisissez la sauvegarde à restaurer.',
            'sauvegarde.exists' => 'Sauvegarde introuvable.',
            'suffixe.required' => 'Le nom de la base cible est obligatoire.',
            'suffixe.regex' => 'Nom de base invalide : lettres minuscules, chiffres et « _ » uniquement.',
            'suffixe.max' => 'Nom de base trop long (44 caractères au plus).',
            'motif.required' => 'Le motif de la restauration est obligatoire.',
        ]);
        try {
            $d = $restauration->demander(Sauvegarde::where('ulid', $donnees['sauvegarde'])->firstOrFail(), $donnees['suffixe'], $donnees['motif'],
                (bool) ($donnees['reconstituer_declencheurs'] ?? false), $request->user());
        } catch (SauvegardeException $e) {
            return back()->withInput()->withErrors(['suffixe' => $e->getMessage()]);
        }

        return redirect()->route('sauvegardes.restaurations.show', $d)
            ->with('success', 'Demande enregistrée : elle doit être approuvée par une autre personne (rôle ApprobateurRestauration).');
    }

    public function show(RestaurationDemande $demande)
    {
        $demande->load('sauvegarde', 'demandeur', 'approbateur', 'restaurations');

        return view('sauvegardes.restaurations.show', [
            'demande' => $demande,
            'journal' => HistoriqueSauvegarde::where('objet_type', 'restauration')
                ->where(fn ($q) => $q->where('objet_id', $demande->id)->orWhere('objet_libelle', $demande->base_cible))
                ->orderByDesc('id')->get(),
        ]);
    }

    public function decider(Request $request, RestaurationDemande $demande, RestaurationBase $restauration)
    {
        $donnees = $request->validate([
            'decision' => ['required', 'in:approuver,refuser'],
            'motif' => ['nullable', 'string', 'max:1000', 'required_if:decision,refuser'],
        ], ['motif.required_if' => 'Le motif du refus est obligatoire.']);
        try {
            $restauration->decider($demande, $donnees['decision'] === 'approuver', $donnees['motif'] ?? null, $request->user());
        } catch (SauvegardeException $e) {
            return back()->with('error', $e->getMessage());
        }

        return back()->with('success', $donnees['decision'] === 'approuver'
            ? 'Restauration approuvée : elle sera exécutée par le planificateur dans une base neuve.'
            : 'Restauration refusée.');
    }

    public function annuler(Request $request, RestaurationDemande $demande, RestaurationBase $restauration)
    {
        $utilisateur = $request->user();
        $autorise = ((int) $demande->demandeur_id === (int) $utilisateur->id && $utilisateur->can('demander-restauration'))
            || $utilisateur->can('approuver-restauration');
        abort_unless($autorise, 403);
        try {
            $restauration->annuler($demande, $utilisateur);
        } catch (SauvegardeException $e) {
            return back()->with('error', $e->getMessage());
        }

        return back()->with('success', 'Demande de restauration annulée.');
    }
}

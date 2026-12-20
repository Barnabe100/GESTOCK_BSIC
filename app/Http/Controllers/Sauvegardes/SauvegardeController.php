<?php

namespace App\Http\Controllers\Sauvegardes;

use App\Http\Controllers\Controller;
use App\Models\HistoriqueSauvegarde;
use App\Models\Restauration;
use App\Models\Sauvegarde;
use App\Models\SauvegardeParametres;
use App\Models\SauvegardeVerification;
use App\Sauvegardes\EtatSauvegardes;
use App\Sauvegardes\GestionnaireSauvegardes;
use App\Sauvegardes\JournalSauvegardes;
use App\Sauvegardes\RetentionSauvegardes;
use App\Sauvegardes\SauvegardeException;
use App\Sauvegardes\VerificationSauvegarde;
use App\Sauvegardes\VerrouOccupeException;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Module de sauvegarde : supervision et opérations courantes.
 *
 * Le web ne lance jamais d'export ni de restauration : une sauvegarde ou une
 * vérification demandée ici est mise en file et exécutée par le planificateur
 * (processus technique). Aucune route de téléchargement d'archive.
 */
class SauvegardeController extends Controller
{
    public function tableauDeBord(EtatSauvegardes $etat)
    {
        return view('sauvegardes.tableau-de-bord', [
            'etat' => $etat->evaluer(),
            'parametres' => SauvegardeParametres::courants(),
            'recentes' => Sauvegarde::with('politique')->latest('id')->limit(8)->get(),
            'restaurations' => Restauration::with('sauvegarde')->latest('id')->limit(5)->get(),
            'alertesRecentes' => HistoriqueSauvegarde::where('action', 'alerte')->orderByDesc('id')->limit(10)->get(),
        ]);
    }

    public function historique(Request $request)
    {
        $filtres = $request->validate([
            'statut' => ['nullable', Rule::in(array_keys(Sauvegarde::LIBELLES_STATUTS))],
            'type' => ['nullable', Rule::in([Sauvegarde::MANUELLE, Sauvegarde::AUTOMATIQUE])],
        ]);
        $sauvegardes = Sauvegarde::with('politique', 'demandeur')
            ->when($filtres['statut'] ?? null, fn ($q, $v) => $q->where('statut', $v))
            ->when($filtres['type'] ?? null, fn ($q, $v) => $q->where('type', $v))
            ->orderByDesc('id')->paginate(25)->withQueryString();

        return view('sauvegardes.historique', compact('sauvegardes', 'filtres'));
    }

    public function show(Sauvegarde $sauvegarde)
    {
        $sauvegarde->load('politique', 'demandeur', 'verifications');

        return view('sauvegardes.show', [
            'sauvegarde' => $sauvegarde,
            'restaurations' => Restauration::where('sauvegarde_id', $sauvegarde->id)->orderByDesc('id')->get(),
            'journal' => HistoriqueSauvegarde::where('objet_type', 'sauvegarde')->where('objet_id', $sauvegarde->id)->orderByDesc('id')->get(),
        ]);
    }

    public function journal(Request $request)
    {
        $action = $request->validate(['action' => ['nullable', Rule::in(array_keys(JournalSauvegardes::LIBELLES))]])['action'] ?? null;
        $entrees = HistoriqueSauvegarde::query()
            ->when($action, fn ($q, $v) => $q->where('action', $v))
            ->orderByDesc('id')->paginate(50)->withQueryString();

        return view('sauvegardes.journal', ['entrees' => $entrees, 'action' => $action]);
    }

    /** Sauvegarde manuelle : mise en file, exécutée par le planificateur. */
    public function store(Request $request, GestionnaireSauvegardes $gestionnaire)
    {
        $donnees = $request->validate([
            'motif' => ['nullable', 'string', 'max:500', 'required_if:protegee,1'],
            'protegee' => ['nullable', 'boolean'],
        ], ['motif.required_if' => 'Le motif est obligatoire pour une sauvegarde protégée.']);

        $s = $gestionnaire->demander($request->user(), $donnees['motif'] ?? null, (bool) ($donnees['protegee'] ?? false));

        return redirect()->route('sauvegardes.show', $s)
            ->with('success', 'Sauvegarde demandée : elle sera réalisée au prochain passage du planificateur (en général dans la minute).');
    }

    public function verifier(Request $request, Sauvegarde $sauvegarde, VerificationSauvegarde $verification)
    {
        $niveau = $request->validate(['niveau' => ['required', Rule::in([SauvegardeVerification::STANDARD, SauvegardeVerification::COMPLETE])]])['niveau'];
        if (! in_array($sauvegarde->statut, [Sauvegarde::TERMINEE, Sauvegarde::VERIFIEE, Sauvegarde::CORROMPUE], true)) {
            return back()->with('error', 'Cette sauvegarde ne peut pas être vérifiée (statut : '.$sauvegarde->libelleStatut().').');
        }
        if ($sauvegarde->verifications()->whereIn('statut', [SauvegardeVerification::DEMANDEE, SauvegardeVerification::EN_COURS])->exists()) {
            return back()->with('warning', 'Une vérification de cette sauvegarde est déjà en attente.');
        }
        $verification->demander($sauvegarde, $niveau, $request->user());

        return back()->with('success', 'Vérification demandée : elle sera réalisée au prochain passage du planificateur.');
    }

    public function proteger(Request $request, Sauvegarde $sauvegarde, RetentionSauvegardes $retention)
    {
        $donnees = $request->validate([
            'protegee' => ['required', 'boolean'],
            'motif' => ['required', 'string', 'max:500'],
        ], ['motif.required' => 'Le motif est obligatoire.']);
        if ($sauvegarde->statut === Sauvegarde::SUPPRIMEE) {
            return back()->with('error', 'Cette sauvegarde est supprimée.');
        }
        $retention->proteger($sauvegarde, (bool) $donnees['protegee'], $donnees['motif'], $request->user());

        return back()->with('success', $donnees['protegee'] ? 'Sauvegarde protégée contre la purge.' : 'Protection retirée.');
    }

    public function destroy(Request $request, Sauvegarde $sauvegarde, RetentionSauvegardes $retention)
    {
        $motif = $request->validate(['motif' => ['required', 'string', 'max:500']], ['motif.required' => 'Le motif de la suppression est obligatoire.'])['motif'];
        try {
            $retention->supprimer($sauvegarde, $motif, $request->user());
        } catch (VerrouOccupeException) {
            return back()->with('error', 'Une opération de sauvegarde est en cours : réessayer dans quelques minutes.');
        } catch (SauvegardeException $e) {
            return back()->with('error', $e->getMessage());
        }

        return redirect()->route('sauvegardes.historique')->with('success', 'Sauvegarde supprimée (archive et manifeste effacés, catalogue conservé).');
    }
}

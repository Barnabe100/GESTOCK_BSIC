<?php

namespace App\Http\Controllers;

use App\Models\InterimValidation;
use App\Models\User;
use App\Organisation\RefusOrganisation;
use App\Services\GestionInterims;
use Illuminate\Http\Request;

/**
 * Désignation et révocation des remplaçants temporaires de validation
 * supérieure (décision du 01/12/2026 : le remplaçant, de la même entité,
 * prend la place d'un titulaire pendant une période bornée). Réservé à la
 * gestion des comptes (capacité gerer-utilisateurs, vérifiée par le
 * middleware des routes) ; toutes les règles sont appliquées par
 * GestionInterims. Aucune modification de dates : révoquer puis désigner.
 */
class InterimValidationController extends Controller
{
    use Concerns\ResoutIdentifiantsPublics;

    public function index()
    {
        $actifs = User::with(['agence', 'departement'])->whereNull('desactive_le')->orderBy('name')->get()
            ->filter(fn (User $u) => $u->entiteDeValidation() !== null);
        $libelle = fn (User $u) => InterimValidation::libelle($u->entiteDeValidation());

        return view('users.interims', [
            'interims' => InterimValidation::with(['remplacant', 'remplace', 'auteur'])->latest('id')->get(),
            // Titulaires en fonction (validateurs remplaçables).
            'titulaires' => $actifs->filter(fn (User $u) => $u->superieur && $u->hasRole('Superieur'))
                ->map(fn (User $u) => ['user' => $u, 'entite' => $libelle($u)])->values(),
            // Remplaçants possibles : comptes actifs, non bloqués, non titulaires ;
            // l'appartenance à l'entité du titulaire est contrôlée par le serveur.
            'remplacants' => $actifs->filter(fn (User $u) => ! $u->bloque && ! $u->superieur)
                ->map(fn (User $u) => ['user' => $u, 'entite' => $libelle($u)])->values(),
            'aSignaler' => GestionInterims::entitesAvecUnSeulValidateur(),
        ]);
    }

    public function store(Request $request)
    {
        $request->validate([
            'remplace_id' => 'required|integer|exists:users,id',
            'user_id' => 'required|integer|exists:users,id|different:remplace_id',
            'debut_le' => 'required|date_format:Y-m-d|after_or_equal:today',
            'fin_le' => 'required|date_format:Y-m-d|after_or_equal:debut_le',
            'motif' => 'nullable|string|max:255',
        ], [
            'remplace_id.required' => 'Choisissez le validateur remplacé.',
            'user_id.required' => 'Choisissez le remplaçant.',
            'user_id.different' => 'Le remplaçant doit être une autre personne que le validateur remplacé.',
            'debut_le.required' => 'La date de début est obligatoire.',
            'debut_le.after_or_equal' => 'La date de début ne peut pas être antérieure à aujourd\'hui.',
            'fin_le.required' => 'La date de fin est obligatoire.',
            'fin_le.after_or_equal' => 'La date de fin doit suivre la date de début.',
        ]);

        try {
            app(GestionInterims::class)->designer(User::findOrFail($request->remplace_id), User::findOrFail($request->user_id),
                $request->debut_le, $request->fin_le, $request->motif, auth()->user());
        } catch (RefusOrganisation $e) {
            return back()->withInput()->with('error', $e->getMessage());
        }

        return redirect()->route('interims.index')->with('success', 'Remplaçant temporaire désigné.');
    }

    public function revoquer($id)
    {
        // Lot 3 (D13) : identifiant public ULID ; un ancien identifiant numérique
        // n'est pas accepté sur une action (404).
        app(GestionInterims::class)->revoquer($this->trouverParIdentifiantPublic(InterimValidation::class, $id), auth()->user());

        return redirect()->route('interims.index')->with('success', 'Intérim révoqué.');
    }
}

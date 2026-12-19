<?php

namespace App\Http\Controllers;

use App\Organisation\ContinuiteOperations;

/**
 * Lot K (E-04) : page dédiée des alertes de continuité (lecture seule),
 * réservée à l'administration des comptes (gerer-utilisateurs). Les
 * tableaux de bord existants (R-4) ne sont pas modifiés.
 */
class ContinuiteController extends Controller
{
    public function index(ContinuiteOperations $continuite)
    {
        $alertes = $continuite->alertes();
        $titulaires = collect(array_keys(ContinuiteOperations::ROLES_DECISION))
            ->mapWithKeys(fn ($role) => [$role => $continuite->titulairesActifs($role)]);

        return view('continuite.index', compact('alertes', 'titulaires'));
    }
}

<?php

namespace App\Http\Controllers;

use App\TableauxDeBord\Espaces;
use App\TableauxDeBord\Indicateurs;
use Illuminate\Http\Request;

/**
 * Tableaux de bord par profil (dossier de validation, version 4).
 *
 * - E10 étendu : chaque espace est calculé CÔTÉ SERVEUR, uniquement si
 *   l'utilisateur possède le rôle correspondant ET les capacités de l'espace
 *   (Q1-P1, App\TableauxDeBord\Espaces). Une donnée non autorisée n'est ni
 *   calculée ni transmise à la vue.
 * - Q1 : tableau du rôle prioritaire, synthèse personnelle « Mes demandes »,
 *   onglets vers les autres espaces autorisés avec compteurs d'alerte.
 * - Un onglet ne confère aucun droit : un espace demandé (?espace=…) sans le
 *   rôle et les capacités requis est refusé (403).
 * - Le tableau de bord n'exécute aucune action : les décisions et opérations
 *   restent dans leurs écrans, sous leurs contrôles existants.
 */
class DashboardController extends Controller
{
    public const MESSAGE_SANS_ROLE = 'Aucun rôle n’est attribué à votre compte : le tableau de bord n’est pas accessible. Contactez votre administrateur.';

    public function index(Request $requete)
    {
        $user = $requete->user();

        if ($user->getRoleNames()->isEmpty()) {
            return redirect()->route('mon.profil')->with('error', self::MESSAGE_SANS_ROLE);
        }

        $accessibles = Espaces::accessibles($user);
        $demande = $requete->query('espace');

        if ($demande !== null) {
            abort_unless(is_string($demande) && in_array($demande, $accessibles, true), 403);
        }

        $actif = $demande ?? ($accessibles[0] ?? null);

        // Onglets : autres espaces autorisés, avec leur compteur d'alerte. Le
        // lien « Mes demandes » renvoie à l'espace Demandeur si le rôle est
        // détenu, sinon à la liste personnelle existante.
        $onglets = [];
        foreach ($accessibles as $espace) {
            $onglets[] = [
                'espace' => $espace,
                'libelle' => Espaces::libelle($espace),
                'actif' => $espace === $actif,
                'compteur' => $espace === $actif ? null : Espaces::instance($espace)->compteur($user),
            ];
        }

        return view('dashboard', [
            'espace' => $actif,
            'onglets' => $onglets,
            'aEspaceDemandeur' => in_array('demandeur', $accessibles, true),
            'mesDemandes' => $actif === 'demandeur' ? null : Indicateurs::mesDemandes($user),
            'd' => $actif ? Espaces::instance($actif)->donnees($user, $requete) : [],
        ]);
    }
}

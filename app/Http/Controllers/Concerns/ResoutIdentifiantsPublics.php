<?php

namespace App\Http\Controllers\Concerns;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Str;

/**
 * Évolution du module Demandes, lot 3 (D13 à D15) : résolution des
 * identifiants publics dans les contrôleurs.
 *
 * - Un ULID valide désigne la ressource (URL canonique).
 * - Un ancien identifiant numérique n'est accepté que pour une consultation
 *   (GET ou HEAD) : le contrôleur fait d'abord SES contrôles d'autorisation
 *   habituels, puis redirige en 302 vers l'URL canonique (versUrlCanonique).
 *   Aucune redirection n'a donc lieu vers une ressource non autorisée.
 * - Toute autre valeur, ou un identifiant numérique sur une action (POST, PUT,
 *   PATCH, DELETE), donne 404 : un ancien formulaire ne peut plus agir.
 * - Résoudre un identifiant n'autorise rien : les politiques restent la seule
 *   protection (D15).
 */
trait ResoutIdentifiantsPublics
{
    /**
     * @template T of Model
     *
     * @param  class-string<T>  $classe
     * @return T
     */
    protected function trouverParIdentifiantPublic(string $classe, mixed $valeur, ?\Closure $requete = null): Model
    {
        $valeur = (string) $valeur;
        $query = $classe::query();

        if ($requete) {
            $requete($query);
        }

        if (Str::isUlid($valeur)) {
            return $query->where('ulid', strtolower($valeur))->firstOrFail();
        }

        if (ctype_digit($valeur) && $this->consultationAvecAncienIdentifiant()) {
            return $query->whereKey((int) $valeur)->firstOrFail();
        }

        abort(404);
    }

    /** Variante verrouillée (lockForUpdate), pour les actions transactionnelles. */
    protected function trouverParIdentifiantPublicVerrouille(string $classe, mixed $valeur, ?\Closure $requete = null): Model
    {
        return $this->trouverParIdentifiantPublic($classe, $valeur, function (Builder $q) use ($requete) {
            if ($requete) {
                $requete($q);
            }
            $q->lockForUpdate();
        });
    }

    /**
     * D14 : à appeler APRÈS les contrôles d'autorisation. Redirection 302 vers
     * l'URL canonique (ULID en minuscules) si la ressource a été demandée par un
     * ancien identifiant ou un ULID non canonique ; null sinon (pas de boucle :
     * l'URL canonique ne redirige jamais).
     */
    protected function versUrlCanonique(Model $modele, mixed $valeur): ?RedirectResponse
    {
        if ((string) $valeur === (string) $modele->getRouteKey()) {
            return null;
        }

        $route = request()->route();
        $parametres = $route->parameters();

        foreach ($parametres as $nom => $v) {
            if ((string) $v === (string) $valeur) {
                $parametres[$nom] = $modele->getRouteKey();
            }
        }

        return redirect()->to(route($route->getName(), $parametres + request()->query()), 302);
    }

    private function consultationAvecAncienIdentifiant(): bool
    {
        return request()->isMethod('GET') || request()->isMethod('HEAD');
    }
}

<?php

namespace App\Organisation;

use App\Models\Agence;
use App\Models\Departement;
use App\Models\Service;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/**
 * Lot U (C2, décision U-7) : rattachement organisationnel cohérent d'un compte,
 * Agence → Département → Service.
 *
 * - Un champ transmis prend sa valeur (vide = aucun rattachement) ; un champ
 *   NON transmis garde la valeur actuelle du compte : une modification qui ne
 *   concerne pas le rattachement ne le remplace jamais.
 * - Rattachement inchangé : conservé tel quel (aucune réécriture silencieuse,
 *   même d'un rattachement ancien incohérent, qui reste signalable).
 * - Rattachement nouveau ou modifié : entités existantes ; le département
 *   appartient à l'agence ; le service appartient au département ; un service
 *   exige son département, un département son agence.
 */
final class RattachementCompte
{
    public const CHAMPS = ['agence_id', 'departement_id', 'service_id'];

    /** Arbitrage métier : l'agence est obligatoire pour les comptes rattachés. */
    public const MESSAGE_AGENCE_OBLIGATOIRE = 'L’agence est obligatoire : chaque utilisateur doit être rattaché à une agence (seuls les comptes d’installation et les comptes techniques déclarés en sont dispensés).';

    /**
     * Arbitrage métier (rattachement obligatoire) : l'agence est exigée pour
     * tout compte qui relève du rattachement organisationnel. Exceptions
     * existantes conservées : comptes d'installation et comptes déclarés
     * techniques (ClassementComptes::horsRattachement). La cohérence
     * agence → département → service reste contrôlée par valider().
     *
     * @param  array{agence_id: mixed, departement_id: mixed, service_id: mixed}  $valeurs
     */
    public static function agenceManquante(array $valeurs, ?string $email, ?int $id = null): bool
    {
        $agence = $valeurs['agence_id'] ?? null;

        return ($agence === null || $agence === '')
            && ! \App\Comptes\ClassementComptes::horsRattachement($email, $id);
    }

    /** @throws ValidationException */
    public static function exigerAgence(array $valeurs, ?string $email, ?int $id = null): void
    {
        if (self::agenceManquante($valeurs, $email, $id)) {
            throw ValidationException::withMessages(['agence_id' => self::MESSAGE_AGENCE_OBLIGATOIRE]);
        }
    }

    /**
     * Cohérence hiérarchique (règle de valider()) pour un traitement par lot
     * comme l'import : messages au lieu d'une exception, aucune écriture.
     *
     * @param  array{agence_id: ?int, departement_id: ?int, service_id: ?int}  $ids
     * @return list<string>
     */
    public static function incoherences(array $ids): array
    {
        try {
            self::valider($ids);
        } catch (ValidationException $e) {
            return array_values(array_unique(\Illuminate\Support\Arr::flatten($e->errors())));
        }

        return [];
    }

    /** @return array{agence_id: ?int, departement_id: ?int, service_id: ?int} */
    public static function valeurs(Request $request, ?User $actuel = null): array
    {
        $valeurs = [];
        foreach (self::CHAMPS as $champ) {
            if ($request->has($champ)) {
                $brut = $request->input($champ);
                $valeurs[$champ] = ($brut === null || $brut === '') ? null : $brut;
            } else {
                $valeurs[$champ] = $actuel?->{$champ};
            }
        }

        return $valeurs;
    }

    /**
     * Contrôle complet, avant toute écriture.
     *
     * @param  array{agence_id: mixed, departement_id: mixed, service_id: mixed}  $valeurs
     * @return array{agence_id: ?int, departement_id: ?int, service_id: ?int}
     *
     * @throws ValidationException
     */
    public static function valider(array $valeurs, ?User $actuel = null): array
    {
        $erreurs = [];
        foreach (self::CHAMPS as $champ) {
            $v = $valeurs[$champ];
            if ($v !== null && filter_var($v, FILTER_VALIDATE_INT) === false) {
                $erreurs[$champ] = 'Rattachement invalide.';
            }
        }
        if ($erreurs !== []) {
            throw ValidationException::withMessages($erreurs);
        }

        $valeurs = array_map(fn ($v) => $v === null ? null : (int) $v, $valeurs);

        if ($actuel !== null && $valeurs === [
            'agence_id' => $actuel->agence_id === null ? null : (int) $actuel->agence_id,
            'departement_id' => $actuel->departement_id === null ? null : (int) $actuel->departement_id,
            'service_id' => $actuel->service_id === null ? null : (int) $actuel->service_id,
        ]) {
            return $valeurs;
        }

        ['agence_id' => $agenceId, 'departement_id' => $departementId, 'service_id' => $serviceId] = $valeurs;

        if ($agenceId !== null && ! Agence::whereKey($agenceId)->exists()) {
            $erreurs['agence_id'] = 'L’agence sélectionnée n’existe pas.';
        }

        if ($departementId !== null) {
            $departement = Departement::find($departementId);
            if ($departement === null) {
                $erreurs['departement_id'] = 'Le département sélectionné n’existe pas.';
            } elseif ($agenceId === null) {
                $erreurs['agence_id'] = 'Choisissez l’agence du département sélectionné.';
            } elseif ((int) $departement->agence_id !== $agenceId) {
                $erreurs['departement_id'] = 'Le département sélectionné n’appartient pas à l’agence sélectionnée.';
            }
        }

        if ($serviceId !== null) {
            $service = Service::find($serviceId);
            if ($service === null) {
                $erreurs['service_id'] = 'Le service sélectionné n’existe pas.';
            } elseif ($departementId === null) {
                $erreurs['departement_id'] = 'Choisissez le département du service sélectionné.';
            } elseif ((int) $service->departement_id !== $departementId) {
                $erreurs['service_id'] = 'Le service sélectionné n’appartient pas au département sélectionné.';
            }
        }

        if ($erreurs !== []) {
            throw ValidationException::withMessages($erreurs);
        }

        return $valeurs;
    }
}

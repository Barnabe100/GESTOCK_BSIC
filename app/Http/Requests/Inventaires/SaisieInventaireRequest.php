<?php

namespace App\Http\Requests\Inventaires;

use Illuminate\Foundation\Http\FormRequest;

/**
 * Saisie du comptage. Les quantités sont contrôlées par le service (entier
 * positif ou nul, champ vide = aucune saisie, jamais zéro par défaut).
 */
class SaisieInventaireRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true; // politique « piloter » appliquée par le contrôleur
    }

    public function rules(): array
    {
        return [
            'saisies' => ['required', 'array', 'min:1'],
            'saisies.*' => ['array'],
            'saisies.*.quantite' => ['nullable'],
            'saisies.*.recompter' => ['nullable'],
            'saisies.*.motif_ecart' => ['nullable', 'string', 'max:1000'],
            'saisies.*.regularisation' => ['nullable'],
            'saisies.*.motif_regularisation' => ['nullable', 'string', 'max:1000'],
        ];
    }

    public function messages(): array
    {
        return MessagesInventaire::MESSAGES;
    }

    /** Saisies normalisées pour le service. */
    public function saisies(): array
    {
        $resultat = [];
        foreach ((array) $this->input('saisies', []) as $id => $s) {
            if (! is_array($s) || filter_var($id, FILTER_VALIDATE_INT) === false) {
                continue;
            }
            $ligne = ['quantite' => isset($s['quantite']) ? (string) $s['quantite'] : null, 'recompter' => ! empty($s['recompter'])];
            if (array_key_exists('motif_ecart', $s)) {
                $ligne['motif_ecart'] = $s['motif_ecart'];
            }
            if (array_key_exists('regularisation_presente', $s)) {
                $ligne['regularisation'] = ! empty($s['regularisation']);
                $ligne['motif_regularisation'] = $s['motif_regularisation'] ?? null;
            }
            $resultat[(int) $id] = $ligne;
        }

        return $resultat;
    }
}

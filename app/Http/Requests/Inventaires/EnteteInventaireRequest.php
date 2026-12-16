<?php

namespace App\Http\Requests\Inventaires;

use Illuminate\Foundation\Http\FormRequest;

/** Modification de la période, du libellé et des participants (droits : contrôleur). */
class EnteteInventaireRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true; // la politique « piloter » est appliquée par le contrôleur sur l'inventaire résolu
    }

    public function rules(): array
    {
        return [
            'date_debut' => ['required', 'date_format:Y-m-d'],
            'date_fin' => ['required', 'date_format:Y-m-d', 'after_or_equal:date_debut'],
            'libelle' => ['nullable', 'string', 'max:255'],
            'participants' => ['nullable', 'string', 'max:2000'],
        ];
    }

    public function messages(): array
    {
        return MessagesInventaire::MESSAGES;
    }
}

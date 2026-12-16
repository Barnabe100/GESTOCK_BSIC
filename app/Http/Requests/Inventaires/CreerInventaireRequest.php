<?php

namespace App\Http\Requests\Inventaires;

use App\Models\Inventaire;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class CreerInventaireRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('create', Inventaire::class) ?? false;
    }

    public function rules(): array
    {
        return [
            'type' => ['required', Rule::in(array_keys(Inventaire::TYPES))],
            'date_debut' => ['required', 'date_format:Y-m-d'],
            'date_fin' => ['required', 'date_format:Y-m-d', 'after_or_equal:date_debut'],
            'libelle' => ['nullable', 'string', 'max:255'],
            'participants' => ['nullable', 'string', 'max:2000'],
            'articles' => ['nullable', 'array'],
            'articles.*' => ['integer'],
        ];
    }

    public function messages(): array
    {
        return MessagesInventaire::MESSAGES;
    }
}

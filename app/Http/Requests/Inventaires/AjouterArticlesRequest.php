<?php

namespace App\Http\Requests\Inventaires;

use Illuminate\Foundation\Http\FormRequest;

class AjouterArticlesRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true; // politique « piloter » appliquée par le contrôleur
    }

    public function rules(): array
    {
        return [
            'articles' => ['required', 'array', 'min:1'],
            'articles.*' => ['integer'],
        ];
    }

    public function messages(): array
    {
        return MessagesInventaire::MESSAGES;
    }
}

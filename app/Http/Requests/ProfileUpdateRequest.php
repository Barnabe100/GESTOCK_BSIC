<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

/**
 * Lot U (C3, décision U-5) : sur son profil personnel, un utilisateur ne
 * modifie que son nom. L'adresse e-mail (identifiant de connexion et adresse
 * de réinitialisation) n'est modifiable que par un administrateur : une valeur
 * transmise par une requête construite est ignorée (jamais validée ni écrite).
 */
class ProfileUpdateRequest extends FormRequest
{
    /**
     * @return array<string, \Illuminate\Contracts\Validation\Rule|array|string>
     */
    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:255'],
        ];
    }
}

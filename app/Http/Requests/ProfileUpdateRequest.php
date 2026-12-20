<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

/**
 * « Mon profil » : informations personnelles de l'utilisateur connecté
 * (prénom et nom). L'adresse e-mail (identifiant de connexion et adresse de
 * réinitialisation) n'est modifiable que par un administrateur (Lot U,
 * décision U-5) : une valeur transmise par une requête construite est
 * ignorée, jamais validée ni écrite. Le mot de passe se change dans
 * « Mon compte » uniquement.
 */
class ProfileUpdateRequest extends FormRequest
{
    /**
     * @return array<string, \Illuminate\Contracts\Validation\Rule|array|string>
     */
    public function rules(): array
    {
        return [
            'prenom' => ['required', 'string', 'max:255'],
            'name' => ['required', 'string', 'max:255'],
        ];
    }

    protected function prepareForValidation(): void
    {
        $this->merge([
            'prenom' => is_string($this->prenom) ? trim($this->prenom) : $this->prenom,
            'name' => is_string($this->name) ? trim($this->name) : $this->name,
        ]);
    }
}

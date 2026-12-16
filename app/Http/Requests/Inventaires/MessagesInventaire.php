<?php

namespace App\Http\Requests\Inventaires;

/** Messages de validation en français du module Inventaire. */
final class MessagesInventaire
{
    public const MESSAGES = [
        'type.required' => 'Le type d’inventaire est obligatoire.',
        'type.in' => 'Le type d’inventaire est invalide.',
        'date_debut.required' => 'La date de début est obligatoire.',
        'date_debut.date_format' => 'La date de début est invalide.',
        'date_fin.required' => 'La date de fin est obligatoire.',
        'date_fin.date_format' => 'La date de fin est invalide.',
        'date_fin.after_or_equal' => 'La date de fin doit être postérieure ou égale à la date de début.',
        'libelle.max' => 'Le libellé ne doit pas dépasser 255 caractères.',
        'participants.max' => 'Les participants ne doivent pas dépasser 2000 caractères.',
        'articles.required' => 'Sélectionnez au moins un article.',
        'articles.min' => 'Sélectionnez au moins un article.',
        'articles.*.integer' => 'Un article sélectionné est invalide.',
        'saisies.required' => 'Aucune saisie à enregistrer.',
        'saisies.*.motif_ecart.max' => 'Le motif d’écart ne doit pas dépasser 1000 caractères.',
        'saisies.*.motif_regularisation.max' => 'Le motif de régularisation ne doit pas dépasser 1000 caractères.',
    ];
}

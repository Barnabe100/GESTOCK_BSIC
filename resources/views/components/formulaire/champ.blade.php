{{--
    Refonte des formulaires : champ homogène (libellé relié au champ par
    « for », marque des champs obligatoires, aide contextuelle, erreur
    affichée sous le champ). Le champ lui-même est passé dans le contenu et
    porte l'identifiant « id ».
    Usage :
    <x-formulaire.champ nom="objet" id="objet" label="Objet" requis aide="…">
        <input type="text" id="objet" name="objet" class="form-control" value="{{ old('objet') }}" required>
    </x-formulaire.champ>
    « nom » est la clé de l'erreur (notation pointée : lignes.0.quantite).
--}}
@props(['nom', 'label', 'id' => null, 'requis' => false, 'aide' => null, 'col' => 'col-md-6'])
@php
    $cible = $id ?? str_replace(['.', '[', ']'], ['_', '_', ''], $nom);
    $enErreur = $errors->has($nom);
@endphp
<div {{ $attributes->merge(['class' => trim($col.' mb-3 champ-formulaire'.($enErreur ? ' a-erreur' : ''))]) }}
    @if ($enErreur) data-erreur-pour="{{ $cible }}" @endif>
    <label for="{{ $cible }}" class="form-label">
        {{ $label }}
        @if ($requis)
            <span class="marque-requis" aria-hidden="true">*</span><span class="visually-hidden"> (obligatoire)</span>
        @endif
    </label>
    {{ $slot }}
    @if ($aide)
        <div id="{{ $cible }}_aide" class="form-text">{{ $aide }}</div>
    @endif
    @error($nom)
        <div id="{{ $cible }}_erreur" class="invalid-feedback d-block" role="alert">{{ $message }}</div>
    @enderror
</div>

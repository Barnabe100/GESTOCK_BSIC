{{-- Refonte : formulaire commun d'un département (création et modification). --}}
@php($agenceChoisie = (string) old('agence_id', $departement->agence_id ?? ''))
<x-formulaire.erreurs />
<x-formulaire.mention-requis />

<x-formulaire.section titre="Informations du département" icone="fa-project-diagram">
    <div class="row">
        <x-formulaire.champ nom="code" id="code" label="Code" requis col="col-md-4" aide="Code unique du département.">
            <input type="text" id="code" name="code" maxlength="255" required aria-describedby="code_aide"
                class="form-control @error('code') is-invalid @enderror" value="{{ old('code', $departement->code ?? '') }}">
        </x-formulaire.champ>

        <x-formulaire.champ nom="nom" id="nom" label="Nom" requis col="col-md-8">
            <input type="text" id="nom" name="nom" maxlength="255" required
                class="form-control @error('nom') is-invalid @enderror" value="{{ old('nom', $departement->nom ?? '') }}">
        </x-formulaire.champ>
    </div>

    <div class="row">
        <x-formulaire.champ nom="agence_id" id="agence_id" label="Agence de rattachement" requis col="col-12">
            <select id="agence_id" name="agence_id" required class="form-control select2"
                data-placeholder="Sélectionner une agence..." data-recherche="toujours">
                <option value=""></option>
                @foreach ($agences as $ag)
                    <option value="{{ $ag->id }}" @selected($agenceChoisie !== '' && $agenceChoisie === (string) $ag->id)>{{ $ag->nom }}</option>
                @endforeach
            </select>
        </x-formulaire.champ>
    </div>
</x-formulaire.section>

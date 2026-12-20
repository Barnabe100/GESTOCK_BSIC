{{-- Refonte : formulaire commun d'un service (création et modification). Le code est attribué automatiquement (lot F). --}}
@php($departementChoisi = (string) old('departement_id', $service->departement_id ?? ''))
<x-formulaire.erreurs />
<x-formulaire.mention-requis />

<x-formulaire.section titre="Informations du service" icone="fa-sitemap">
    <div class="row">
        <x-formulaire.champ nom="nom" id="nom" label="Nom" requis col="col-md-6">
            <input type="text" id="nom" name="nom" maxlength="255" required
                class="form-control @error('nom') is-invalid @enderror" value="{{ old('nom', $service->nom ?? '') }}">
        </x-formulaire.champ>

        <x-formulaire.champ nom="localisation" id="localisation" label="Localisation" col="col-md-6">
            <input type="text" id="localisation" name="localisation" maxlength="255"
                class="form-control @error('localisation') is-invalid @enderror" value="{{ old('localisation', $service->localisation ?? '') }}">
        </x-formulaire.champ>
    </div>

    <div class="row">
        <x-formulaire.champ nom="departement_id" id="departement_id" label="Département de rattachement" requis col="col-12">
            <select id="departement_id" name="departement_id" required class="form-control select2"
                data-placeholder="Sélectionner un département..." data-recherche="toujours">
                <option value=""></option>
                @foreach ($departements as $dep)
                    <option value="{{ $dep->id }}" @selected($departementChoisi !== '' && $departementChoisi === (string) $dep->id)>{{ $dep->nom }}</option>
                @endforeach
            </select>
        </x-formulaire.champ>
    </div>
</x-formulaire.section>

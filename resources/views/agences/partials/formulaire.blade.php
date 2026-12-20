{{-- Refonte : formulaire commun d'une agence (création et modification). --}}
<x-formulaire.erreurs />
<x-formulaire.mention-requis />

<x-formulaire.section titre="Identification de l’entité" icone="fa-building">
    <div class="row">
        <x-formulaire.champ nom="code" id="code" label="Code" requis col="col-md-4" aide="Code unique de l’entité.">
            <input type="text" id="code" name="code" maxlength="255" required aria-describedby="code_aide"
                class="form-control @error('code') is-invalid @enderror" value="{{ old('code', $agence->code ?? '') }}">
        </x-formulaire.champ>

        <x-formulaire.champ nom="nom" id="nom" label="Nom" requis col="col-md-8">
            <input type="text" id="nom" name="nom" maxlength="255" required
                class="form-control @error('nom') is-invalid @enderror" value="{{ old('nom', $agence->nom ?? '') }}">
        </x-formulaire.champ>
    </div>

    <div class="row">
        <x-formulaire.champ nom="lieu" id="lieu" label="Lieu" col="col-md-8">
            <input type="text" id="lieu" name="lieu" maxlength="255"
                class="form-control @error('lieu') is-invalid @enderror" value="{{ old('lieu', $agence->lieu ?? '') }}">
        </x-formulaire.champ>

        {{-- « Agence » par défaut ; « Siège » uniquement pour l'entité siège (un seul siège actif). --}}
        <x-formulaire.champ nom="type" id="type" label="Type" col="col-md-4"
            aide="« Agence » par défaut ; choisir « Siège » uniquement pour le siège.">
            <select id="type" name="type" class="form-select @error('type') is-invalid @enderror" aria-describedby="type_aide">
                @if ($agence && ! $agence->estQualifiee())
                    <option value="" @selected(old('type', '') === '')>Non qualifiée</option>
                @endif
                <option value="AGENCE" @selected(old('type', $agence ? $agence->type : 'AGENCE') === 'AGENCE')>Agence</option>
                <option value="SIEGE" @selected(old('type', $agence->type ?? null) === 'SIEGE')>Siège</option>
            </select>
        </x-formulaire.champ>
    </div>
</x-formulaire.section>

{{-- Refonte : formulaire commun d'un fournisseur (création et modification). Le code n'est plus demandé (lot G). --}}
<x-formulaire.erreurs />
<x-formulaire.mention-requis />

<x-formulaire.section titre="Identification" icone="fa-truck">
    <div class="row">
        <x-formulaire.champ nom="nom" id="nom" label="Nom" requis col="col-md-6">
            <input type="text" id="nom" name="nom" maxlength="255" required
                class="form-control @error('nom') is-invalid @enderror" value="{{ old('nom', $fournisseur->nom ?? '') }}">
        </x-formulaire.champ>

        <x-formulaire.champ nom="email" id="email" label="Adresse e-mail" col="col-md-6" aide="Facultatif. Exemple : contact@exemple.com">
            <input type="email" id="email" name="email" maxlength="255" aria-describedby="email_aide"
                class="form-control @error('email') is-invalid @enderror" value="{{ old('email', $fournisseur->email ?? '') }}">
        </x-formulaire.champ>
    </div>
</x-formulaire.section>

<x-formulaire.section titre="Coordonnées" icone="fa-address-card">
    <div class="row">
        <x-formulaire.champ nom="telephone" id="telephone" label="Téléphone" col="col-md-4">
            <input type="tel" id="telephone" name="telephone" maxlength="255"
                class="form-control @error('telephone') is-invalid @enderror" value="{{ old('telephone', $fournisseur->telephone ?? '') }}">
        </x-formulaire.champ>

        <x-formulaire.champ nom="adresse" id="adresse" label="Adresse" col="col-md-8">
            <input type="text" id="adresse" name="adresse" maxlength="255"
                class="form-control @error('adresse') is-invalid @enderror" value="{{ old('adresse', $fournisseur->adresse ?? '') }}">
        </x-formulaire.champ>
    </div>
</x-formulaire.section>

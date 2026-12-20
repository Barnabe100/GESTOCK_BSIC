{{-- Refonte : formulaire commun d'une catégorie (création et modification). Le code est attribué automatiquement (lot F). --}}
<x-formulaire.erreurs />
<x-formulaire.mention-requis />

<x-formulaire.section titre="Informations de la catégorie" icone="fa-tags">
    <div class="row">
        <x-formulaire.champ nom="libelle" id="libelle" label="Libellé de la catégorie" requis col="col-12">
            <input type="text" id="libelle" name="libelle" maxlength="255" required placeholder="Ex. : Informatique"
                class="form-control @error('libelle') is-invalid @enderror" value="{{ old('libelle', $categorie->libelle ?? '') }}">
        </x-formulaire.champ>

        <x-formulaire.champ nom="description" id="description" label="Description" col="col-12">
            <textarea id="description" name="description" rows="3" placeholder="Description de la catégorie"
                class="form-control @error('description') is-invalid @enderror">{{ old('description', $categorie->description ?? '') }}</textarea>
        </x-formulaire.champ>
    </div>
</x-formulaire.section>

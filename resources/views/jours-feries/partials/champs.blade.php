{{-- Refonte : champs communs d'un jour férié (création et modification). --}}
<x-formulaire.erreurs />
<x-formulaire.mention-requis />

<x-formulaire.section titre="Jour férié" icone="fa-calendar-day">
    <div class="row">
        <x-formulaire.champ nom="date" id="date" label="Date" requis col="col-md-4">
            <input type="date" id="date" name="date" required
                class="form-control @error('date') is-invalid @enderror" value="{{ $date }}">
        </x-formulaire.champ>

        <x-formulaire.champ nom="libelle" id="libelle" label="Libellé" requis col="col-md-8">
            <input type="text" id="libelle" name="libelle" maxlength="150" required
                class="form-control @error('libelle') is-invalid @enderror" value="{{ $libelle }}">
        </x-formulaire.champ>
    </div>

    {{-- JF-3 : motif obligatoire pour toute opération qui porte sur une date passée. --}}
    <div class="row">
        <x-formulaire.champ nom="motif" id="motif" label="Motif" col="col-12"
            aide="Obligatoire si la date (actuelle ou nouvelle) est passée : les indicateurs de délais sont alors recalculés à l’affichage avec le calendrier à jour ; aucune donnée enregistrée n’est modifiée.">
            <textarea id="motif" name="motif" rows="2" maxlength="500" aria-describedby="motif_aide"
                class="form-control @error('motif') is-invalid @enderror">{{ old('motif') }}</textarea>
        </x-formulaire.champ>
    </div>
</x-formulaire.section>

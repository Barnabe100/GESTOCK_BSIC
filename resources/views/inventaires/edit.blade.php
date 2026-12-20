@extends('includes.master')

@section('title', 'Modifier l’inventaire')

@section('content')
    <x-formulaire.carte titre="Modifier l'inventaire {{ $inventaire->reference }}">
        @include('inventaires.partials.erreurs')
        <form method="POST" action="{{ route('inventaires.update', $inventaire) }}" data-envoi-unique>
            @csrf
            @method('PUT')
            <x-formulaire.mention-requis />

            <x-formulaire.section titre="Informations générales" icone="fa-clipboard-list"
                aide="Le type d’inventaire n’est plus modifiable après la création.">
                <div class="row">
                    <x-champ-lecture label="Type" col="col-md-6">{{ $inventaire->libelleType() }}</x-champ-lecture>
                    <x-formulaire.champ nom="date_debut" id="date_debut" label="Début du comptage" requis col="col-md-3">
                        <input type="date" id="date_debut" name="date_debut" value="{{ old('date_debut', $inventaire->date_debut->format('Y-m-d')) }}" required
                            class="form-control @error('date_debut') is-invalid @enderror">
                    </x-formulaire.champ>
                    <x-formulaire.champ nom="date_fin" id="date_fin" label="Fin du comptage" requis col="col-md-3" aide="Égale ou postérieure au début.">
                        <input type="date" id="date_fin" name="date_fin" value="{{ old('date_fin', $inventaire->date_fin->format('Y-m-d')) }}" required aria-describedby="date_fin_aide"
                            class="form-control @error('date_fin') is-invalid @enderror">
                    </x-formulaire.champ>
                </div>
                <div class="row">
                    <x-formulaire.champ nom="libelle" id="libelle" label="Libellé" col="col-md-6">
                        <input type="text" id="libelle" name="libelle" value="{{ old('libelle', $inventaire->libelle) }}" maxlength="255"
                            class="form-control @error('libelle') is-invalid @enderror">
                    </x-formulaire.champ>
                    <x-formulaire.champ nom="participants" id="participants" label="Participants (information libre)" col="col-md-6">
                        <textarea id="participants" name="participants" rows="2" maxlength="2000"
                            class="form-control @error('participants') is-invalid @enderror">{{ old('participants', $inventaire->participants) }}</textarea>
                    </x-formulaire.champ>
                </div>
            </x-formulaire.section>
            <x-actions-formulaire :retour="route('inventaires.show', $inventaire)" />
        </form>
    </x-formulaire.carte>
@endsection

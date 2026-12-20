@extends('includes.master')

@php $edition = $politique->exists; @endphp
@section('title', $edition ? 'Modifier une politique de sauvegarde' : 'Ajouter une politique de sauvegarde')

@section('content')
    <x-formulaire.carte :titre="$edition ? 'Modifier la politique « '.$politique->nom.' »' : 'Ajouter une politique de sauvegarde'">
        <form method="POST" action="{{ $edition ? route('sauvegardes.politiques.update', $politique) : route('sauvegardes.politiques.store') }}" data-envoi-unique>
            @csrf
            @if ($edition)
                @method('PUT')
            @endif
            <x-formulaire.erreurs />
            <x-formulaire.mention-requis />

            <x-formulaire.section titre="Planification" icone="fa-calendar-alt"
                aide="Heure du serveur ({{ config('app.timezone') }}). Une échéance manquée est rattrapée une seule fois au passage suivant du planificateur.">
                <div class="row">
                    <x-formulaire.champ nom="nom" id="nom" label="Nom" requis col="col-md-6">
                        <input type="text" id="nom" name="nom" maxlength="100" required class="form-control @error('nom') is-invalid @enderror" value="{{ old('nom', $politique->nom) }}">
                    </x-formulaire.champ>
                    <x-formulaire.champ nom="frequence" id="frequence" label="Fréquence" requis col="col-md-3">
                        <select id="frequence" name="frequence" required class="form-select @error('frequence') is-invalid @enderror">
                            @foreach (\App\Models\SauvegardePolitique::FREQUENCES as $code => $libelle)
                                <option value="{{ $code }}" @selected(old('frequence', $politique->frequence) === $code)>{{ $libelle }}</option>
                            @endforeach
                        </select>
                    </x-formulaire.champ>
                    <x-formulaire.champ nom="heure" id="heure" label="Heure" requis col="col-md-3">
                        <input type="time" id="heure" name="heure" required class="form-control @error('heure') is-invalid @enderror" value="{{ old('heure', $politique->heure) }}">
                    </x-formulaire.champ>
                </div>
                <div class="row">
                    <div class="col-md-8 mb-3 champ-formulaire">
                        <fieldset>
                            <legend class="form-label fs-6">Jours (politique hebdomadaire)</legend>
                            @foreach (\App\Models\SauvegardePolitique::JOURS as $num => $jour)
                                <div class="form-check form-check-inline">
                                    <input class="form-check-input" type="checkbox" id="jour_{{ $num }}" name="jours[]" value="{{ $num }}"
                                        @checked(in_array($num, array_map('intval', old('jours', $politique->jours ?? [])), true))>
                                    <label class="form-check-label" for="jour_{{ $num }}">{{ $jour }}</label>
                                </div>
                            @endforeach
                            @error('jours')<div class="invalid-feedback d-block" role="alert">{{ $message }}</div>@enderror
                        </fieldset>
                    </div>
                    <x-formulaire.champ nom="jour_du_mois" id="jour_du_mois" label="Jour du mois (politique mensuelle)" col="col-md-4" aide="De 1 à 28.">
                        <input type="number" id="jour_du_mois" name="jour_du_mois" min="1" max="28" aria-describedby="jour_du_mois_aide"
                            class="form-control @error('jour_du_mois') is-invalid @enderror" value="{{ old('jour_du_mois', $politique->jour_du_mois) }}">
                    </x-formulaire.champ>
                </div>
            </x-formulaire.section>

            <x-formulaire.section titre="Conservation" icone="fa-archive"
                aide="Nombre de sauvegardes vérifiées conservées : la plus récente de chaque jour, semaine et mois. Les autres sont purgées automatiquement après chaque sauvegarde réussie de la politique.">
                <div class="row">
                    @foreach (['conserver_quotidiennes' => 'Quotidiennes', 'conserver_hebdomadaires' => 'Hebdomadaires', 'conserver_mensuelles' => 'Mensuelles'] as $champ => $libelle)
                        <x-formulaire.champ :nom="$champ" :id="$champ" :label="$libelle" requis col="col-md-3">
                            <input type="number" id="{{ $champ }}" name="{{ $champ }}" min="0" required
                                class="form-control @error($champ) is-invalid @enderror" value="{{ old($champ, $politique->{$champ}) }}">
                        </x-formulaire.champ>
                    @endforeach
                    <x-formulaire.champ nom="duree_max_jours" id="duree_max_jours" label="Durée maximale (jours)" col="col-md-3" aide="Facultatif.">
                        <input type="number" id="duree_max_jours" name="duree_max_jours" min="1" max="3650" aria-describedby="duree_max_jours_aide"
                            class="form-control @error('duree_max_jours') is-invalid @enderror" value="{{ old('duree_max_jours', $politique->duree_max_jours) }}">
                    </x-formulaire.champ>
                </div>
                <div class="form-check mb-3">
                    <input type="hidden" name="active" value="0">
                    <input class="form-check-input" type="checkbox" id="active" name="active" value="1" @checked(old('active', $politique->active))>
                    <label class="form-check-label" for="active">Politique active</label>
                </div>
            </x-formulaire.section>

            <x-actions-formulaire :retour="route('sauvegardes.politiques.index')" />
        </form>
    </x-formulaire.carte>
@endsection

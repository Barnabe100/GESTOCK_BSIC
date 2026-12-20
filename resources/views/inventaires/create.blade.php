@extends('includes.master')

@section('title', 'Nouvel inventaire')

@section('content')
    <x-formulaire.carte titre="Créer un inventaire">
        @include('inventaires.partials.erreurs')
        <form method="POST" action="{{ route('inventaires.store') }}" id="form-creation-inventaire" data-envoi-unique>
            @csrf
            <x-formulaire.mention-requis />

            <x-formulaire.section titre="Informations générales" lettre="A">
                <div class="row">
                    <fieldset class="col-md-6 mb-3 champ-formulaire {{ $errors->has('type') ? 'a-erreur' : '' }}" aria-describedby="type_aide">
                        <legend class="form-label fs-6">Type d’inventaire <span class="marque-requis" aria-hidden="true">*</span><span class="visually-hidden"> (obligatoire)</span></legend>
                        <div class="d-flex flex-wrap gap-3">
                            @foreach (\App\Models\Inventaire::TYPES as $code => $libelle)
                                <div class="form-check">
                                    <input class="form-check-input choix-type" type="radio" name="type" id="type-{{ $code }}" value="{{ $code }}"
                                        @checked(old('type', \App\Models\Inventaire::TYPE_PARTIEL) === $code) required>
                                    <label class="form-check-label" for="type-{{ $code }}">{{ $libelle }}</label>
                                </div>
                            @endforeach
                        </div>
                        <div id="type_aide" class="form-text">Général : tous les articles actifs, et les articles archivés qui ont encore du stock. Partiel : les articles que vous sélectionnez.</div>
                        @error('type')
                            <div class="invalid-feedback d-block" role="alert">{{ $message }}</div>
                        @enderror
                    </fieldset>
                    <x-formulaire.champ nom="date_debut" id="date_debut" label="Début du comptage" requis col="col-md-3">
                        <input type="date" id="date_debut" name="date_debut" value="{{ old('date_debut', date('Y-m-d')) }}" required
                            class="form-control @error('date_debut') is-invalid @enderror">
                    </x-formulaire.champ>
                    <x-formulaire.champ nom="date_fin" id="date_fin" label="Fin du comptage" requis col="col-md-3" aide="Égale ou postérieure au début.">
                        <input type="date" id="date_fin" name="date_fin" value="{{ old('date_fin', date('Y-m-d')) }}" required aria-describedby="date_fin_aide"
                            class="form-control @error('date_fin') is-invalid @enderror">
                    </x-formulaire.champ>
                </div>
                <div class="row">
                    <x-formulaire.champ nom="libelle" id="libelle" label="Libellé" col="col-md-6">
                        <input type="text" id="libelle" name="libelle" value="{{ old('libelle') }}" maxlength="255" placeholder="Facultatif"
                            class="form-control @error('libelle') is-invalid @enderror">
                    </x-formulaire.champ>
                    <x-formulaire.champ nom="participants" id="participants" label="Participants" col="col-md-6"
                        aide="Facultatif : noms des personnes présentes au comptage (information libre).">
                        <textarea id="participants" name="participants" rows="2" maxlength="2000" aria-describedby="participants_aide"
                            class="form-control @error('participants') is-invalid @enderror">{{ old('participants') }}</textarea>
                    </x-formulaire.champ>
                </div>
            </x-formulaire.section>

            <div id="zone-articles">
                <x-formulaire.section titre="Articles à inventorier" lettre="B"
                    aide="Inventaire partiel : vous pourrez en ajouter ou en retirer avant la soumission.">
                    @foreach (['articles', 'articles.*'] as $cleErreur)
                        @error($cleErreur)
                            <div class="invalid-feedback d-block mb-2" role="alert">{{ $message }}</div>
                        @enderror
                    @endforeach
                    @include('inventaires.partials.choix-articles')
                </x-formulaire.section>
            </div>

            <x-actions-formulaire :retour="route('inventaires.index')" libelle="Créer l'inventaire" />
        </form>
    </x-formulaire.carte>
@endsection

@push('scripts')
    <script>
            // La pile « scripts » est rendue deux fois par le gabarit : exécution unique, après le chargement du DOM.
            if (!window.gestokInventaire_creationType) {
                window.gestokInventaire_creationType = true;
                document.addEventListener('DOMContentLoaded', function () {

        (function () {
            function majZone() {
                const partiel = document.getElementById('type-PARTIEL').checked;
                document.getElementById('zone-articles').style.display = partiel ? '' : 'none';
                document.querySelectorAll('#zone-articles .choix-article').forEach(c => { if (!partiel) { c.checked = false; } });
            }
            document.addEventListener('change', function (e) { if (e.target.classList.contains('choix-type')) { majZone(); } });
            majZone();
        })();

                });
            }
        </script>
@endpush

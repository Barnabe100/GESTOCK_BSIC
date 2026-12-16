@extends('includes.master')

@section('title', 'Nouvel inventaire')

@section('content')
    <div class="container-fluid mt-4">
        <div class="card shadow-sm">
            <div class="card-header bg-primary text-white">
                <h5 class="mb-0">Créer un inventaire</h5>
            </div>
            <div class="card-body">
                @include('inventaires.partials.erreurs')
                <form method="POST" action="{{ route('inventaires.store') }}" id="form-creation-inventaire">
                    @csrf
                    <div class="row">
                        <div class="col-md-6 mb-3">
                            <label class="form-label">Type d'inventaire <span class="text-danger">*</span></label>
                            <div class="d-flex flex-wrap gap-3">
                                @foreach (\App\Models\Inventaire::TYPES as $code => $libelle)
                                    <div class="form-check">
                                        <input class="form-check-input choix-type" type="radio" name="type" id="type-{{ $code }}" value="{{ $code }}"
                                            @checked(old('type', \App\Models\Inventaire::TYPE_PARTIEL) === $code) required>
                                        <label class="form-check-label" for="type-{{ $code }}">{{ $libelle }}</label>
                                    </div>
                                @endforeach
                            </div>
                            <small class="text-muted d-block">Général : tous les articles actifs, et les articles archivés qui ont encore du stock. Partiel : les articles que vous sélectionnez.</small>
                        </div>
                        <div class="col-md-3 mb-3">
                            <label class="form-label" for="date_debut">Début du comptage <span class="text-danger">*</span></label>
                            <input type="date" id="date_debut" name="date_debut" value="{{ old('date_debut', date('Y-m-d')) }}" class="form-control" required>
                        </div>
                        <div class="col-md-3 mb-3">
                            <label class="form-label" for="date_fin">Fin du comptage <span class="text-danger">*</span></label>
                            <input type="date" id="date_fin" name="date_fin" value="{{ old('date_fin', date('Y-m-d')) }}" class="form-control" required>
                        </div>
                    </div>
                    <div class="row">
                        <div class="col-md-6 mb-3">
                            <label class="form-label" for="libelle">Libellé</label>
                            <input type="text" id="libelle" name="libelle" value="{{ old('libelle') }}" maxlength="255" class="form-control" placeholder="Facultatif">
                        </div>
                        <div class="col-md-6 mb-3">
                            <label class="form-label" for="participants">Participants</label>
                            <textarea id="participants" name="participants" rows="2" maxlength="2000" class="form-control" placeholder="Facultatif : noms des personnes présentes au comptage (information libre)">{{ old('participants') }}</textarea>
                        </div>
                    </div>

                    <div id="zone-articles" class="mb-3">
                        <h6>Articles à inventorier <small class="text-muted">(inventaire partiel ; vous pourrez en ajouter ou en retirer avant la soumission)</small></h6>
                        @include('inventaires.partials.choix-articles')
                    </div>

                    <x-actions-formulaire :retour="route('inventaires.index')" libelle="Créer l'inventaire" />
                </form>
            </div>
        </div>
    </div>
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

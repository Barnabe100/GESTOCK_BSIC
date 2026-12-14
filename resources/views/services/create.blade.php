@extends('includes.master')

@section('title', 'Nouveau service')

@section('content')

    <div class="container-fluid mt-4">
        <div class="card shadow-sm">

            <div class="card-header bg-primary text-white">
                <h5 class="mb-0">Créer un service</h5>
            </div>

            <div class="card-body">

                <form method="POST" action="{{ route('services.store') }}">
                    @csrf

                    {{-- Lot F : le code n’est plus demandé ni affiché. Lot G : Nom et Localisation sur une
                         ligne, Département sur toute la largeur, boutons regroupés. --}}
                    <div class="row">
                        <div class="col-md-6 mb-3">
                            <label class="form-label">Nom</label>
                            <span class="text-danger">*</span>
                            <input type="text" name="nom" class="form-control" value="{{ old('nom') }}" required>
                        </div>

                        <div class="col-md-6 mb-3">
                            <label class="form-label">Localisation</label>
                            <input type="text" name="localisation" class="form-control"
                                value="{{ old('localisation') }}">
                        </div>
                    </div>

                    <div class="row">
                        <div class="col-md-12 mb-3">
                            <label class="form-label">Département</label>
                            <span class="text-danger">*</span>
                            <select name="departement_id" class="form-control select2" required>
                                <option value=""></option>
                                @foreach ($departements as $dep)
                                    <option value="{{ $dep->id }}" {{ old('departement_id') == $dep->id ? 'selected' : '' }}>{{ $dep->nom }}</option>
                                @endforeach
                            </select>
                        </div>
                    </div>

                    <x-actions-formulaire :retour="route('services.index')" />

                </form>

            </div>
        </div>
    </div>

@endsection

@push('scripts')
    <script>
        $(document).ready(function() {

            $('.select2').select2({
                placeholder: 'Sélectionner ...',
                allowClear: true,
                width: '100%'
            });

        });
    </script>
@endpush

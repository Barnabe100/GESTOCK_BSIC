@extends('includes.master')

@section('title', 'Modifier service')

@section('content')

    <div class="container-fluid mt-4">
        <div class="card shadow-sm">

            <div class="card-header bg-primary text-white">
                <h5 class="mb-0">Modifier le service</h5>
            </div>

            <div class="card-body">

                <form method="POST" action="{{ route('services.update', $service->id) }}">
                    @csrf
                    @method('PUT')

                    {{-- Lot F : le code n’est plus demandé ni affiché. Lot G : même disposition que la création. --}}
                    <div class="row">
                        <div class="col-md-6 mb-3">
                            <label class="form-label">Nom</label>
                            <input type="text" name="nom" class="form-control"
                                value="{{ old('nom', $service->nom) }}">
                        </div>

                        <div class="col-md-6 mb-3">
                            <label class="form-label">Localisation</label>
                            <input type="text" name="localisation" class="form-control"
                                value="{{ old('localisation', $service->localisation) }}">
                        </div>
                    </div>

                    <div class="row">
                        <div class="col-md-12 mb-3">
                            <label class="form-label">Département</label>
                            <select name="departement_id" class="form-control select2">
                                @foreach ($departements as $dep)
                                    <option value="{{ $dep->id }}"
                                        {{ $dep->id == $service->departement_id ? 'selected' : '' }}>
                                        {{ $dep->nom }}
                                    </option>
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

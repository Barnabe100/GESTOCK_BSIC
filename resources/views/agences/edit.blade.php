@extends('includes.master')

@section('title', 'Modifier agence')

@section('content')

    <div class="container-fluid mt-4">
        <div class="card shadow-sm">

            <div class="card-header bg-primary text-white">
                <h5 class="mb-0">Modifier l'agence</h5>
            </div>

            <div class="card-body">

                <form method="POST" action="{{ route('agences.update', $agence->id) }}">
                    @csrf
                    @method('PUT')

                    <div class="row">
                        <div class="col-md-4 mb-3">
                            <label class="form-label">Code</label>
                            <input type="text" name="code" class="form-control"
                                value="{{ old('code', $agence->code) }}">
                        </div>

                        <div class="col-md-8 mb-3">
                            <label class="form-label">Nom</label>
                            <input type="text" name="nom" class="form-control"
                                value="{{ old('nom', $agence->nom) }}">
                        </div>
                    </div>

                    <div class="row">
                        <div class="col-md-8 mb-3">
                            <label class="form-label">Lieu</label>
                            <input type="text" name="lieu" class="form-control"
                                value="{{ old('lieu', $agence->lieu) }}">
                        </div>

                        <div class="col-md-4 mb-3">
                            <label class="form-label">Type</label>
                            <select name="type" class="form-control">
                                @if (!$agence->estQualifiee())
                                    <option value="" selected>Non qualifiée</option>
                                @endif
                                <option value="AGENCE" {{ old('type', $agence->type) === 'AGENCE' ? 'selected' : '' }}>Agence</option>
                                <option value="SIEGE" {{ old('type', $agence->type) === 'SIEGE' ? 'selected' : '' }}>Siège</option>
                            </select>
                        </div>
                    </div>

                    <x-actions-formulaire :retour="route('agences.index')" />

                </form>

            </div>
        </div>
    </div>

@endsection

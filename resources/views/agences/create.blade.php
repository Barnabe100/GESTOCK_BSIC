@extends('includes.master')

@section('title', 'Nouvelle agence')

@section('content')

    <div class="container-fluid mt-4">
        <div class="card shadow-sm">

            <div class="card-header bg-primary text-white">
                <h5 class="mb-0">Créer une agence</h5>
            </div>

            <div class="card-body">

                <form method="POST" action="{{ route('agences.store') }}">
                    @csrf

                    {{-- Lot G : code court et type sur une portion de ligne, nom et lieu sur le reste. --}}
                    <div class="row">
                        <div class="col-md-4 mb-3">
                            <label class="form-label">Code</label>
                            <span class="text-danger">*</span>
                            <input type="text" name="code" class="form-control" value="{{ old('code') }}" required>
                        </div>

                        <div class="col-md-8 mb-3">
                            <label class="form-label">Nom</label>
                            <span class="text-danger">*</span>
                            <input type="text" name="nom" class="form-control" value="{{ old('nom') }}" required>
                        </div>
                    </div>

                    <div class="row">
                        <div class="col-md-8 mb-3">
                            <label class="form-label">Lieu</label>
                            <input type="text" name="lieu" class="form-control" value="{{ old('lieu') }}">
                        </div>

                        <div class="col-md-4 mb-3">
                            <label class="form-label" for="type">Type</label>
                            {{-- « Agence » par défaut ; « Siège » uniquement pour l'entité siège (un seul siège actif). --}}
                            <select name="type" id="type" class="form-control">
                                <option value="AGENCE" {{ old('type', 'AGENCE') === 'AGENCE' ? 'selected' : '' }}>Agence</option>
                                <option value="SIEGE" {{ old('type') === 'SIEGE' ? 'selected' : '' }}>Siège</option>
                            </select>
                            <div class="form-text">« Agence » par défaut ; choisir « Siège » uniquement pour le siège.</div>
                        </div>
                    </div>

                    <x-actions-formulaire :retour="route('agences.index')" />

                </form>

            </div>
        </div>
    </div>

@endsection

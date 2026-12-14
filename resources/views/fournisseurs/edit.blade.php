@extends('includes.master')

@section('title', 'Modifier fournisseur')

@section('content')

    <div class="container-fluid mt-4">
        <div class="card shadow-sm">

            <div class="card-header bg-primary text-white">
                <h5 class="mb-0">Modifier le fournisseur</h5>
            </div>

            <div class="card-body">

                @if ($errors->any())
                    <div class="alert alert-danger">
                        <ul class="mb-0">
                            @foreach ($errors->all() as $error)
                                <li>{{ $error }}</li>
                            @endforeach
                        </ul>
                    </div>
                @endif

                <form method="POST" action="{{ route('fournisseurs.update', $fournisseur->id) }}">
                    @csrf
                    @method('PUT')

                    {{-- Lot G : le code fournisseur n’est plus demandé ni affiché (les anciens codes restent en base).
                         Nom et email sur une ligne, téléphone et adresse sur la suivante. --}}
                    <div class="row">
                        <div class="col-md-6 mb-3">
                            <label class="form-label">Nom</label>
                            <span class="text-danger">*</span>
                            <input type="text" name="nom" class="form-control @error('nom') is-invalid @enderror" value="{{ old('nom', $fournisseur->nom) }}" required>
                            @error('nom')
                                <div class="invalid-feedback">{{ $message }}</div>
                            @enderror
                        </div>

                        <div class="col-md-6 mb-3">
                            <label class="form-label">Email</label>
                            <input type="email" name="email" class="form-control" value="{{ old('email', $fournisseur->email) }}">
                        </div>
                    </div>

                    <div class="row">
                        <div class="col-md-4 mb-3">
                            <label class="form-label">Téléphone</label>
                            <input type="text" name="telephone" class="form-control" value="{{ old('telephone', $fournisseur->telephone) }}">
                        </div>

                        <div class="col-md-8 mb-3">
                            <label class="form-label">Adresse</label>
                            <input type="text" name="adresse" class="form-control" value="{{ old('adresse', $fournisseur->adresse) }}">
                        </div>
                    </div>

                    <x-actions-formulaire :retour="route('fournisseurs.index')" />

                </form>

            </div>
        </div>
    </div>

@endsection

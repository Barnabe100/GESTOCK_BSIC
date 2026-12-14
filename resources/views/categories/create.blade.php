@extends('includes.master')

@section('title', 'Nouvelle catégorie')

@section('content')

    <div class="container-fluid mt-4">
        <div class="card shadow-sm">

            <div class="card-header bg-primary text-white">
                <h5 class="mb-0">Créer une catégorie</h5>
            </div>

            <div class="card-body">

                @if (session('success'))
                    <div class="alert alert-success">
                        {{ session('success') }}
                    </div>
                @endif

                @if ($errors->any())
                    <div class="alert alert-danger">
                        <ul class="mb-0">
                            @foreach ($errors->all() as $error)
                                <li>{{ $error }}</li>
                            @endforeach
                        </ul>
                    </div>
                @endif

                <form method="POST" action="{{ route('categories.store') }}">
                    @csrf

                    {{-- Lot F : le code n’est plus demandé ni affiché. Lot G : libellé et description sur toute la largeur. --}}
                    <div class="row">
                        <div class="col-md-12 mb-3">
                            <label class="form-label">Libellé de la catégorie</label>
                            <span class="text-danger">*</span>
                            <input type="text" name="libelle" class="form-control @error('libelle') is-invalid @enderror"
                                placeholder="Ex: Informatique" value="{{ old('libelle') }}" required>
                            @error('libelle')
                                <div class="invalid-feedback">{{ $message }}</div>
                            @enderror
                        </div>

                        <div class="col-md-12 mb-3">
                            <label class="form-label">Description</label>
                            <textarea name="description" class="form-control @error('description') is-invalid @enderror" rows="3"
                                placeholder="Description de la catégorie">{{ old('description') }}</textarea>
                            @error('description')
                                <div class="invalid-feedback">{{ $message }}</div>
                            @enderror
                        </div>
                    </div>

                    <x-actions-formulaire :retour="route('categories.index')" />

                </form>

            </div>
        </div>
    </div>

@endsection

@extends('includes.master')

@section('title', 'Modifier catégorie')

@section('content')

    <div class="container-fluid mt-4">
        <div class="card shadow-sm">

            <div class="card-header bg-primary text-white">
                <h5 class="mb-0">Modifier la catégorie</h5>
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

                <form method="POST" action="{{ route('categories.update', $categorie->id) }}">
                    @csrf
                    @method('PUT')

                    {{-- Lot F : le code n’est plus demandé ni affiché. Lot G : même disposition que la création. --}}
                    <div class="row">
                        <div class="col-md-12 mb-3">
                            <label class="form-label">Libellé</label>
                            <input type="text" name="libelle" class="form-control @error('libelle') is-invalid @enderror"
                                value="{{ old('libelle', $categorie->libelle) }}" required>
                            @error('libelle')
                                <div class="invalid-feedback">{{ $message }}</div>
                            @enderror
                        </div>

                        <div class="col-md-12 mb-3">
                            <label class="form-label">Description</label>
                            <textarea name="description" class="form-control @error('description') is-invalid @enderror" rows="3">{{ old('description', $categorie->description) }}</textarea>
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

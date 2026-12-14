@extends('includes.master')

@section('title', 'Détail fournisseur')

@section('content')

    <div class="container-fluid mt-4">
        <div class="card shadow-sm">

            <div class="card-header bg-primary text-white d-flex justify-content-between align-items-center">
                <h5 class="mb-0">Détail du fournisseur</h5>
                <a href="{{ route('fournisseurs.index') }}" class="btn btn-light btn-sm">
                    <i class="fas fa-arrow-left"></i> Retour
                </a>
            </div>

            <div class="card-body">

                {{-- Lot G : le code fournisseur n’est plus affiché ; même disposition que le formulaire. --}}
                <div class="row">
                    <x-champ-lecture label="Nom">{{ $fournisseur->nom }}</x-champ-lecture>
                    <x-champ-lecture label="Email">{{ $fournisseur->email }}</x-champ-lecture>
                </div>

                <div class="row">
                    <x-champ-lecture label="Téléphone" col="col-md-4">{{ $fournisseur->telephone }}</x-champ-lecture>
                    <x-champ-lecture label="Adresse" col="col-md-8">{{ $fournisseur->adresse }}</x-champ-lecture>
                </div>

                <x-actions-fiche :retour="route('fournisseurs.index')" :modifier="route('fournisseurs.edit', $fournisseur->id)" />

            </div>
        </div>
    </div>

@endsection

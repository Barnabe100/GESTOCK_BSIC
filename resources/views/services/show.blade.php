@extends('includes.master')

@section('title', 'Détail service')

@section('content')

    <div class="container-fluid mt-4">
        <div class="card shadow-sm">

            <div class="card-header bg-primary text-white d-flex justify-content-between align-items-center">
                <h5 class="mb-0">Détail du service</h5>
                <a href="{{ route('services.index') }}" class="btn btn-light btn-sm">
                    <i class="fas fa-arrow-left"></i> Retour
                </a>
            </div>

            <div class="card-body">

                {{-- Lot F : le code n’est plus affiché. Lot G : même disposition que le formulaire. --}}
                <div class="row">
                    <x-champ-lecture label="Nom">{{ $service->nom }}</x-champ-lecture>
                    <x-champ-lecture label="Localisation">{{ $service->localisation }}</x-champ-lecture>
                </div>

                <div class="row">
                    <x-champ-lecture label="Département" col="col-md-12">{{ $service->departement->nom ?? '' }}</x-champ-lecture>
                </div>

                <x-actions-fiche :retour="route('services.index')" :modifier="route('services.edit', $service->id)" />

            </div>
        </div>
    </div>

@endsection

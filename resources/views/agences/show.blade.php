@extends('includes.master')

@section('title', 'Détail agence')

@section('content')

    <div class="container-fluid mt-4">
        <div class="card shadow-sm">

            <div class="card-header bg-primary text-white d-flex justify-content-between align-items-center">
                <h5 class="mb-0">Détail de l'agence</h5>
                <a href="{{ route('agences.index') }}" class="btn btn-light btn-sm">
                    <i class="fas fa-arrow-left"></i> Retour
                </a>
            </div>

            <div class="card-body">

                <div class="row">
                    <x-champ-lecture label="Code" col="col-md-4">{{ $agence->code }}</x-champ-lecture>
                    <x-champ-lecture label="Nom" col="col-md-8">{{ $agence->nom }}</x-champ-lecture>
                </div>

                <div class="row">
                    <x-champ-lecture label="Lieu" col="col-md-8">{{ $agence->lieu }}</x-champ-lecture>
                    <x-champ-lecture label="Type" col="col-md-4">{{ $agence->libelleType() }}</x-champ-lecture>
                </div>

                <x-actions-fiche :retour="route('agences.index')" :modifier="route('agences.edit', $agence->id)" />

            </div>
        </div>
    </div>

@endsection

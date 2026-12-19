@extends('includes.master')

@section('title', 'Ajouter un jour férié')

@section('content')

    <div class="container-fluid mt-4">

        <div class="card shadow-sm">

            <div class="card-header bg-primary text-white">
                <h5>Ajouter un jour férié</h5>
            </div>

            <div class="card-body">

                <form method="POST" action="{{ route('jours-feries.store') }}">
                    @csrf

                    @include('jours-feries.partials.champs', ['date' => old('date'), 'libelle' => old('libelle')])

                    <x-actions-formulaire :retour="route('jours-feries.index')" />

                </form>
            </div>
        </div>
    </div>
@endsection

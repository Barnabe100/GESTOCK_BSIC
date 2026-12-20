@extends('includes.master')

@section('title', 'Ajouter un jour férié')

@section('content')

    <x-formulaire.carte titre="Ajouter un jour férié">
        <form method="POST" action="{{ route('jours-feries.store') }}" data-envoi-unique>
            @csrf

            @include('jours-feries.partials.champs', ['date' => old('date'), 'libelle' => old('libelle')])

            <x-actions-formulaire :retour="route('jours-feries.index')" />
        </form>
    </x-formulaire.carte>
@endsection

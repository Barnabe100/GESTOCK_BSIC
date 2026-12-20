@extends('includes.master')

@section('title', 'Nouvelle agence')

@section('content')

    <x-formulaire.carte titre="Créer une agence">
        <form method="POST" action="{{ route('agences.store') }}" data-envoi-unique>
            @csrf

            @include('agences.partials.formulaire', ['agence' => null])

            <x-actions-formulaire :retour="route('agences.index')" />
        </form>
    </x-formulaire.carte>

@endsection

@extends('includes.master')

@section('title', 'Modifier agence')

@section('content')

    <x-formulaire.carte titre="Modifier l’agence">
        <form method="POST" action="{{ route('agences.update', $agence->id) }}" data-envoi-unique>
            @csrf
            @method('PUT')

            @include('agences.partials.formulaire', ['agence' => $agence])

            <x-actions-formulaire :retour="route('agences.index')" />
        </form>
    </x-formulaire.carte>

@endsection

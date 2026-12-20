@extends('includes.master')

@section('title', 'Nouveau service')

@section('content')

    <x-formulaire.carte titre="Créer un service">
        <form method="POST" action="{{ route('services.store') }}" data-envoi-unique>
            @csrf

            @include('services.partials.formulaire', ['service' => null])

            <x-actions-formulaire :retour="route('services.index')" />
        </form>
    </x-formulaire.carte>

@endsection

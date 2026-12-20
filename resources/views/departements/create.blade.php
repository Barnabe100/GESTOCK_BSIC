@extends('includes.master')

@section('title', 'Nouveau département')

@section('content')

    <x-formulaire.carte titre="Créer un département">
        <form method="POST" action="{{ route('departements.store') }}" data-envoi-unique>
            @csrf

            @include('departements.partials.formulaire', ['departement' => null])

            <x-actions-formulaire :retour="route('departements.index')" />
        </form>
    </x-formulaire.carte>

@endsection

@extends('includes.master')

@section('title', 'Modifier département')

@section('content')

    <x-formulaire.carte titre="Modifier le département">
        <form method="POST" action="{{ route('departements.update', $departement->id) }}" data-envoi-unique>
            @csrf
            @method('PUT')

            @include('departements.partials.formulaire', ['departement' => $departement])

            <x-actions-formulaire :retour="route('departements.index')" />
        </form>
    </x-formulaire.carte>

@endsection

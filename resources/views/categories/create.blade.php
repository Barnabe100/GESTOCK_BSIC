@extends('includes.master')

@section('title', 'Nouvelle catégorie')

@section('content')

    <x-formulaire.carte titre="Créer une catégorie">
        <form method="POST" action="{{ route('categories.store') }}" data-envoi-unique>
            @csrf

            @include('categories.partials.formulaire', ['categorie' => null])

            <x-actions-formulaire :retour="route('categories.index')" />
        </form>
    </x-formulaire.carte>

@endsection

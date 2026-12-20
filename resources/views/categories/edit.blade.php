@extends('includes.master')

@section('title', 'Modifier catégorie')

@section('content')

    <x-formulaire.carte titre="Modifier la catégorie">
        <form method="POST" action="{{ route('categories.update', $categorie->id) }}" data-envoi-unique>
            @csrf
            @method('PUT')

            @include('categories.partials.formulaire', ['categorie' => $categorie])

            <x-actions-formulaire :retour="route('categories.index')" />
        </form>
    </x-formulaire.carte>

@endsection

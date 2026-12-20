@extends('includes.master')

@section('title', 'Nouvel article')

@section('content')

    <x-formulaire.carte titre="Créer un article">
        <form method="POST" action="{{ route('articles.store') }}" data-envoi-unique>
            @csrf

            @include('articles.partials.formulaire', ['article' => null])

            <x-actions-formulaire :retour="route('articles.index')" />
        </form>
    </x-formulaire.carte>

@endsection

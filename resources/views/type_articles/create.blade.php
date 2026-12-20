@extends('includes.master')

@section('title', 'Nouveau type d\'article')

@section('content')

    <x-formulaire.carte titre="Créer un type d’article">
        <form method="POST" action="{{ route('type-articles.store') }}" data-envoi-unique>
            @csrf

            @include('type_articles.partials.formulaire', ['typeArticle' => null])

            <x-actions-formulaire :retour="route('type-articles.index')" />
        </form>
    </x-formulaire.carte>

@endsection

@extends('includes.master')

@section('title', 'Modifier le type d\'article')

@section('content')

    <x-formulaire.carte titre="Modifier le type d’article">
        <form method="POST" action="{{ route('type-articles.update', $typeArticle->id) }}" data-envoi-unique>
            @csrf
            @method('PUT')

            @include('type_articles.partials.formulaire', ['typeArticle' => $typeArticle])

            <x-actions-formulaire :retour="route('type-articles.index')" />
        </form>
    </x-formulaire.carte>

@endsection

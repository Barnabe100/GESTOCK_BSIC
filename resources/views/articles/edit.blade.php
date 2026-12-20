@extends('includes.master')

@section('title', 'Modifier article')

@section('content')

    <x-formulaire.carte titre="Modifier l’article">
        <form method="POST" action="{{ route('articles.update', $article->id) }}" data-envoi-unique>
            @csrf
            @method('PUT')

            @include('articles.partials.formulaire', ['article' => $article])

            <x-actions-formulaire :retour="route('articles.index')" />
        </form>
    </x-formulaire.carte>

@endsection

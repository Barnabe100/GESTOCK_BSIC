@extends('includes.master')

@section('title', 'Articles de l’inventaire')

@section('content')
    <div class="container-fluid mt-4">
        <div class="card shadow-sm">
            <div class="card-header bg-primary text-white">
                <h5 class="mb-0">Ajouter des articles à l'inventaire {{ $inventaire->reference }}</h5>
            </div>
            <div class="card-body">
                @include('inventaires.partials.erreurs')
                <p class="small text-muted mb-2">{{ $inventaire->lignes->count() }} article(s) déjà dans l'inventaire. Un article ne peut appartenir qu'à un seul inventaire non validé.</p>
                <form method="POST" action="{{ route('inventaires.articles.ajouter', $inventaire) }}">
                    @csrf
                    @include('inventaires.partials.choix-articles')
                    <x-actions-formulaire class="mt-3" :retour="route('inventaires.show', $inventaire)" libelle="Ajouter la sélection" icone="fa-plus" />
                </form>
            </div>
        </div>
    </div>
@endsection

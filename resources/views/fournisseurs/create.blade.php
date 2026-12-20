@extends('includes.master')

@section('title', 'Nouveau fournisseur')

@section('content')

    <x-formulaire.carte titre="Créer un fournisseur">
        <form method="POST" action="{{ route('fournisseurs.store') }}" data-envoi-unique>
            @csrf

            @include('fournisseurs.partials.formulaire', ['fournisseur' => null])

            <x-actions-formulaire :retour="route('fournisseurs.index')" />
        </form>
    </x-formulaire.carte>

@endsection

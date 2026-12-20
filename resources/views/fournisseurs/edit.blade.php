@extends('includes.master')

@section('title', 'Modifier fournisseur')

@section('content')

    <x-formulaire.carte titre="Modifier le fournisseur">
        <form method="POST" action="{{ route('fournisseurs.update', $fournisseur->id) }}" data-envoi-unique>
            @csrf
            @method('PUT')

            @include('fournisseurs.partials.formulaire', ['fournisseur' => $fournisseur])

            <x-actions-formulaire :retour="route('fournisseurs.index')" />
        </form>
    </x-formulaire.carte>

@endsection

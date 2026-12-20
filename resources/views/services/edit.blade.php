@extends('includes.master')

@section('title', 'Modifier service')

@section('content')

    <x-formulaire.carte titre="Modifier le service">
        <form method="POST" action="{{ route('services.update', $service->id) }}" data-envoi-unique>
            @csrf
            @method('PUT')

            @include('services.partials.formulaire', ['service' => $service])

            <x-actions-formulaire :retour="route('services.index')" />
        </form>
    </x-formulaire.carte>

@endsection

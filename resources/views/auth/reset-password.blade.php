@extends('layouts.auth')

@section('title', 'Nouveau mot de passe')

@section('content')

    {{-- Lot U (U-6) : nouveau mot de passe choisi par le titulaire, politique unique. --}}
    <h5 class="text-center mb-4">

        Choisir un nouveau mot de passe

    </h5>

    <div class="alert alert-info">
        {{ \App\Comptes\PolitiqueMotDePasse::description() }}
    </div>

    @if ($errors->any())
        <div class="alert alert-danger">
            <ul class="mb-0">
                @foreach ($errors->all() as $error)
                    <li>{{ $error }}</li>
                @endforeach
            </ul>
        </div>
    @endif

    <form method="POST" action="{{ route('password.store') }}">

        @csrf

        <input type="hidden" name="token" value="{{ $request->route('token') }}">

        <div class="mb-3">
            <label for="email">Email</label>
            <input type="email" id="email" name="email" class="form-control" value="{{ old('email', $request->email) }}" required autocomplete="username">
        </div>

        <div class="mb-3">
            <label for="password">Nouveau mot de passe</label>
            <input type="password" id="password" name="password" class="form-control" required
                minlength="{{ \App\Comptes\PolitiqueMotDePasse::LONGUEUR_MINIMALE }}" autocomplete="new-password">
        </div>

        <div class="mb-3">
            <label for="password_confirmation">Confirmation du mot de passe</label>
            <input type="password" id="password_confirmation" name="password_confirmation" class="form-control" required
                minlength="{{ \App\Comptes\PolitiqueMotDePasse::LONGUEUR_MINIMALE }}" autocomplete="new-password">
        </div>

        <button class="btn btn-primary w-100 mt-3">

            Enregistrer le nouveau mot de passe

        </button>

    </form>

@endsection

@extends('layouts.auth')

@section('title', 'Mot de passe oublié')

@section('content')

    {{-- Lot U (U-6) : réinitialisation par e-mail, en français ; réponse neutre. --}}
    <h5 class="text-center mb-4">

        Mot de passe oublié

    </h5>

    <p class="text-muted">
        Indiquez l’adresse e-mail de votre compte : si elle correspond à un compte GESTOK, vous recevrez un lien pour
        choisir un nouveau mot de passe. Ce lien est valable pendant une durée limitée et ne peut servir qu’une fois.
    </p>

    @if (session('status'))
        <div class="alert alert-success">
            {{ session('status') }}
        </div>
    @endif

    @if ($errors->any())
        <div class="alert alert-danger">
            {{ $errors->first() }}
        </div>
    @endif

    <form method="POST" action="{{ route('password.email') }}">

        @csrf

        <div class="mb-3">
            <label for="email">Email</label>
            <input type="email" id="email" name="email" class="form-control" value="{{ old('email') }}" required autofocus>
        </div>

        <button class="btn btn-primary w-100 mt-3">

            Recevoir le lien de réinitialisation

        </button>

    </form>

    <div class="text-center mt-3">
        <a href="{{ route('login') }}">Retour à la connexion</a>
    </div>

@endsection

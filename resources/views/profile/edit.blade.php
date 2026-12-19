@extends('includes.master')

@section('title', 'Mon compte')

{{--
    E1 (R20) : page « Mon compte » intégrée au gabarit de l'application (elle
    utilisait le gabarit Breeze, qui exigeait la compilation Vite). Le profil
    ne modifie que le nom (Lot U, U-5) ; le changement volontaire du mot de
    passe applique la politique unique (PolitiqueMotDePasse). La suppression
    du compte par l'utilisateur n'est pas autorisée : aucun formulaire.
--}}
@section('content')
    <div class="container-fluid mt-4">
        <h4 class="mb-3"><i class="fas fa-user-cog me-2"></i>Mon compte</h4>

        {{-- Refus de la suppression du compte (route conservée, Lot 1) : message affiché ici. --}}
        @if ($errors->userDeletion->any())
            <div class="alert alert-danger">
                @foreach ($errors->userDeletion->all() as $message)
                    <div>{{ $message }}</div>
                @endforeach
            </div>
        @endif

        <div class="row g-3">
            <div class="col-lg-6">
                <div class="card shadow-sm h-100">
                    <div class="card-header bg-primary text-white">
                        <h5 class="mb-0">Mes informations</h5>
                    </div>
                    <div class="card-body">
                        @if (session('status') === 'profile-updated')
                            <div class="alert alert-success py-2">Vos informations ont été enregistrées.</div>
                        @endif

                        <form method="POST" action="{{ route('profile.update') }}">
                            @csrf
                            @method('PATCH')

                            <div class="mb-3">
                                <label for="name" class="form-label">Nom</label>
                                <input id="name" name="name" type="text" maxlength="255" required autocomplete="family-name"
                                    class="form-control @error('name') is-invalid @enderror" value="{{ old('name', $user->name) }}">
                                @error('name')
                                    <div class="invalid-feedback">{{ $message }}</div>
                                @enderror
                            </div>

                            <div class="mb-3">
                                <label for="email" class="form-label">Adresse e-mail</label>
                                <input id="email" type="email" class="form-control" value="{{ $user->email }}" disabled>
                                <div class="form-text">L’adresse e-mail ne peut être modifiée que par un administrateur.</div>
                            </div>

                            <button type="submit" class="btn btn-primary"><i class="fas fa-save me-1"></i>Enregistrer</button>
                        </form>
                    </div>
                </div>
            </div>

            <div class="col-lg-6">
                <div class="card shadow-sm h-100">
                    <div class="card-header bg-primary text-white">
                        <h5 class="mb-0">Changer mon mot de passe</h5>
                    </div>
                    <div class="card-body">
                        @if (session('status') === 'password-updated')
                            <div class="alert alert-success py-2">Votre mot de passe a été modifié.</div>
                        @endif

                        <form method="POST" action="{{ route('password.update') }}">
                            @csrf
                            @method('PUT')

                            <div class="mb-3">
                                <label for="update_password_current_password" class="form-label">Mot de passe actuel</label>
                                <input id="update_password_current_password" name="current_password" type="password" autocomplete="current-password"
                                    class="form-control @if ($errors->updatePassword->has('current_password')) is-invalid @endif">
                                @foreach ($errors->updatePassword->get('current_password') as $message)
                                    <div class="invalid-feedback">{{ $message }}</div>
                                @endforeach
                            </div>

                            <div class="mb-3">
                                <label for="update_password_password" class="form-label">Nouveau mot de passe</label>
                                <input id="update_password_password" name="password" type="password" autocomplete="new-password"
                                    class="form-control @if ($errors->updatePassword->has('password')) is-invalid @endif">
                                @foreach ($errors->updatePassword->get('password') as $message)
                                    <div class="invalid-feedback">{{ $message }}</div>
                                @endforeach
                                <div class="form-text">{{ \App\Comptes\PolitiqueMotDePasse::description() }}</div>
                            </div>

                            <div class="mb-3">
                                <label for="update_password_password_confirmation" class="form-label">Confirmation du nouveau mot de passe</label>
                                <input id="update_password_password_confirmation" name="password_confirmation" type="password" autocomplete="new-password"
                                    class="form-control">
                            </div>

                            <button type="submit" class="btn btn-primary"><i class="fas fa-key me-1"></i>Changer le mot de passe</button>
                        </form>
                    </div>
                </div>
            </div>
        </div>
    </div>
@endsection

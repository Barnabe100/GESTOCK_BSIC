@extends('includes.master')

@section('title', 'Mon compte')

{{--
    « Mon compte » : authentification de l'utilisateur connecté. Seul endroit
    où il change son propre mot de passe (mot de passe actuel exigé, politique
    unique PolitiqueMotDePasse). L'adresse e-mail est son identifiant de
    connexion : affichée, modifiable seulement par un administrateur (Lot U,
    U-5). Les informations personnelles se modifient dans « Mon profil ».
    La suppression du compte par l'utilisateur n'est pas autorisée.
--}}
@section('content')
    <div class="container-fluid mt-4">
        <h4 class="mb-3"><i class="fas fa-key me-2"></i>Mon compte</h4>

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
                        <h5 class="mb-0">Changer mon mot de passe</h5>
                    </div>
                    <div class="card-body">
                        @if (session('status') === 'password-updated')
                            <div class="alert alert-success py-2" role="status">Votre mot de passe a été modifié.</div>
                        @endif
                        @if ($errors->updatePassword->any())
                            <div class="alert alert-danger py-2">Le mot de passe n’a pas été modifié : corrigez les champs signalés.</div>
                        @endif

                        <x-formulaire.mention-requis />
                        <form method="POST" action="{{ route('password.update') }}">
                            @csrf
                            @method('PUT')

                            <div class="mb-3">
                                <label for="update_password_current_password" class="form-label">Mot de passe actuel <span class="marque-requis" aria-hidden="true">*</span><span class="visually-hidden"> (obligatoire)</span></label>
                                <input id="update_password_current_password" name="current_password" type="password" autocomplete="current-password" required
                                    class="form-control @if ($errors->updatePassword->has('current_password')) is-invalid @endif">
                                @foreach ($errors->updatePassword->get('current_password') as $message)
                                    <div class="invalid-feedback" role="alert">{{ $message }}</div>
                                @endforeach
                            </div>

                            <div class="mb-3">
                                <label for="update_password_password" class="form-label">Nouveau mot de passe <span class="marque-requis" aria-hidden="true">*</span><span class="visually-hidden"> (obligatoire)</span></label>
                                <input id="update_password_password" name="password" type="password" autocomplete="new-password" required
                                    class="form-control @if ($errors->updatePassword->has('password')) is-invalid @endif">
                                @foreach ($errors->updatePassword->get('password') as $message)
                                    <div class="invalid-feedback" role="alert">{{ $message }}</div>
                                @endforeach
                                <div class="form-text">{{ \App\Comptes\PolitiqueMotDePasse::description() }}</div>
                            </div>

                            <div class="mb-3">
                                <label for="update_password_password_confirmation" class="form-label">Confirmation du nouveau mot de passe <span class="marque-requis" aria-hidden="true">*</span><span class="visually-hidden"> (obligatoire)</span></label>
                                <input id="update_password_password_confirmation" name="password_confirmation" type="password" autocomplete="new-password" required
                                    class="form-control">
                            </div>

                            <button type="submit" class="btn btn-primary"><i class="fas fa-key me-1"></i>Changer le mot de passe</button>
                        </form>
                    </div>
                </div>
            </div>

            <div class="col-lg-6">
                <div class="card shadow-sm h-100">
                    <div class="card-header bg-light">
                        <h5 class="mb-0">Identifiant de connexion</h5>
                    </div>
                    <div class="card-body">
                        <label for="email" class="form-label">Adresse e-mail</label>
                        <input id="email" type="email" class="form-control" value="{{ $user->email }}" disabled>
                        <div class="form-text">
                            L’adresse e-mail sert à vous connecter et à réinitialiser votre mot de passe ; seul un administrateur peut la modifier.
                        </div>
                        <p class="form-text mt-3 mb-0">
                            Votre prénom et votre nom se modifient dans <a href="{{ route('mon.profil') }}">Mon profil</a>.
                        </p>
                    </div>
                </div>
            </div>
        </div>
    </div>
@endsection

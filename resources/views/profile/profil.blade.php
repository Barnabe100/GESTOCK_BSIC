@extends('includes.master')

@section('title', 'Mon profil')

{{--
    « Mon profil » : informations personnelles de l'utilisateur connecté.
    Prénom et nom sont modifiables ici ; l'adresse e-mail (identifiant de
    connexion), le rattachement et les rôles sont gérés par l'administration
    et affichés en lecture seule. Le mot de passe se change dans « Mon compte ».
--}}
@section('content')
    <div class="container-fluid mt-4">
        <h4 class="mb-3"><i class="fas fa-user me-2"></i>Mon profil</h4>

        <div class="row g-3">
            <div class="col-lg-6">
                <div class="card shadow-sm h-100">
                    <div class="card-header bg-primary text-white">
                        <h5 class="mb-0">Mes informations personnelles</h5>
                    </div>
                    <div class="card-body">
                        <x-formulaire.mention-requis />
                        <form method="POST" action="{{ route('mon.profil.update') }}" novalidate>
                            @csrf
                            @method('PATCH')

                            <div class="mb-3">
                                <label for="prenom" class="form-label">Prénom <span class="marque-requis" aria-hidden="true">*</span><span class="visually-hidden"> (obligatoire)</span></label>
                                <input id="prenom" name="prenom" type="text" maxlength="255" required autocomplete="given-name"
                                    class="form-control @error('prenom') is-invalid @enderror" value="{{ old('prenom', $user->prenom) }}">
                                @error('prenom')
                                    <div class="invalid-feedback" role="alert">{{ $message }}</div>
                                @enderror
                            </div>

                            <div class="mb-3">
                                <label for="name" class="form-label">Nom <span class="marque-requis" aria-hidden="true">*</span><span class="visually-hidden"> (obligatoire)</span></label>
                                <input id="name" name="name" type="text" maxlength="255" required autocomplete="family-name"
                                    class="form-control @error('name') is-invalid @enderror" value="{{ old('name', $user->name) }}">
                                @error('name')
                                    <div class="invalid-feedback" role="alert">{{ $message }}</div>
                                @enderror
                            </div>

                            <button type="submit" class="btn btn-primary"><i class="fas fa-save me-1"></i>Enregistrer</button>
                        </form>
                    </div>
                </div>
            </div>

            <div class="col-lg-6">
                <div class="card shadow-sm h-100">
                    <div class="card-header bg-light">
                        <h5 class="mb-0">Informations gérées par l’administration</h5>
                    </div>
                    <div class="card-body">
                        <dl class="row mb-0" data-lecture-seule="profil">
                            <dt class="col-sm-4">Adresse e-mail</dt>
                            <dd class="col-sm-8">{{ $user->email }}</dd>
                            <dt class="col-sm-4">Agence</dt>
                            <dd class="col-sm-8">{{ $user->agence->nom ?? '—' }}</dd>
                            <dt class="col-sm-4">Département</dt>
                            <dd class="col-sm-8">{{ $user->departement->nom ?? '—' }}</dd>
                            <dt class="col-sm-4">Service</dt>
                            <dd class="col-sm-8">{{ $user->service->nom ?? '—' }}</dd>
                            <dt class="col-sm-4">Rôles</dt>
                            <dd class="col-sm-8">
                                @forelse ($user->roles as $role)
                                    <span class="badge bg-primary">{{ $role->name }}</span>
                                @empty
                                    <span class="text-muted">Aucun rôle</span>
                                @endforelse
                            </dd>
                        </dl>
                        <p class="form-text mt-3 mb-0">
                            Pour corriger ces informations, adressez-vous à un administrateur.
                            Pour changer votre mot de passe, ouvrez <a href="{{ route('profile.edit') }}">Mon compte</a>.
                        </p>
                    </div>
                </div>
            </div>
        </div>
    </div>
@endsection

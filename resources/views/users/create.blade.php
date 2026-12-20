@extends('includes.master')

@section('title', 'Créer utilisateur')

@section('content')

    <div class="container-fluid mt-4">

        <div class="card shadow-sm">

            <div class="card-header bg-primary text-white">
                <h5>Créer un utilisateur</h5>
            </div>

            <div class="card-body">

                <form method="POST" action="{{ route('users.store') }}">
                    @csrf

                    <div class="row">

                        <div class="col-md-6 mb-3">
                            <label>Nom</label>
                            <span class="text-danger">*</span>
                            <input type="text" name="name" class="form-control" value="{{ old('name') }}" required>
                        </div>

                        <div class="col-md-6 mb-3">
                            <label>Prénom</label>
                            <span class="text-danger">*</span>
                            <input type="text" name="prenom" class="form-control" value="{{ old('prenom') }}" required>
                        </div>





                    </div>
                    <div class="row">

                        <div class="col-md-12 mb-3">
                            <label>Email</label>
                            <span class="text-danger">*</span>
                            <input type="email" name="email" class="form-control" value="{{ old('email') }}" required>

                            @error('email')
                                <div class="alert alert-danger mt-2">
                                    {{ $message }}
                                </div>
                            @enderror
                        </div>
                    </div>

                    <div class="row">


                        {{-- Lot U (U-2, C7) : politique unique ; changement imposé à la première connexion. --}}
                        <div class="col-md-6 mb-3">
                            <label>Mot de passe</label>
                            <span class="text-danger">*</span>
                            <input type="password" name="password" class="form-control" required
                                minlength="{{ \App\Comptes\PolitiqueMotDePasse::LONGUEUR_MINIMALE }}" autocomplete="new-password">
                            <small class="text-muted">{{ \App\Comptes\PolitiqueMotDePasse::description() }}</small>
                        </div>

                        <div class="col-md-6 mb-3">
                            <label>Confirmation du mot de passe</label>
                            <span class="text-danger">*</span>
                            <input type="password" name="password_confirmation" class="form-control" required
                                minlength="{{ \App\Comptes\PolitiqueMotDePasse::LONGUEUR_MINIMALE }}" autocomplete="new-password">
                        </div>

                        @error('password')
                            <div class="alert alert-danger mt-2">
                                {{ $message }}
                            </div>
                        @enderror

                    </div>


                    <div class="row">

                        <div class="col-md-4 mb-3">
                            <label>Agence</label>
                            <span class="text-danger">*</span>
                            <select id="agence_id" name="agence_id" class="form-control select2" data-placeholder="Sélectionner une agence..." data-recherche="toujours">
                                <option value=""></option>
                                @foreach ($agences as $agence)
                                    <option value="{{ $agence->id }}" {{ (string) old('agence_id') === (string) $agence->id ? 'selected' : '' }}>{{ $agence->nom }}</option>
                                @endforeach
                            </select>
                            @error('agence_id')
                                <div class="alert alert-danger mt-2">{{ $message }}</div>
                            @enderror
                        </div>

                        <div class="col-md-4 mb-3">
                            <label>Département</label>

                            <select id="departement_id" name="departement_id" class="form-control select2" data-placeholder="Sélectionner un département..." data-recherche="toujours">
                                <option value=""></option>
                                @foreach ($departements as $dep)
                                    <option value="{{ $dep->id }}" {{ (string) old('departement_id') === (string) $dep->id ? 'selected' : '' }}>{{ $dep->nom }}</option>
                                @endforeach
                            </select>
                            @error('departement_id')
                                <div class="alert alert-danger mt-2">{{ $message }}</div>
                            @enderror
                        </div>

                        <div class="col-md-4 mb-3">
                            <label>Service</label>

                            <select id="service_id" name="service_id" class="form-control select2" data-placeholder="Sélectionner un service..." data-recherche="toujours">
                                <option value=""></option>
                                @foreach ($services as $service)
                                    <option value="{{ $service->id }}" {{ (string) old('service_id') === (string) $service->id ? 'selected' : '' }}>{{ $service->nom }}</option>
                                @endforeach
                            </select>
                            @error('service_id')
                                <div class="alert alert-danger mt-2">{{ $message }}</div>
                            @enderror
                        </div>

                    </div>

                    <div class="form-check mt-3">

                        <input class="form-check-input" type="checkbox" name="superieur" value="1" id="superieur"
                            {{ old('superieur', $user->superieur ?? false) ? 'checked' : '' }}>

                        <label class="form-check-label" for="superieur">

                            Directeur / Supérieur hiérarchique

                        </label>
                            <div class="form-text">Coché : le rôle « Superieur » est attribué automatiquement (désignation tracée) ; décoché : il n’est pas attribué ou il est retiré.</div>

                    </div>

                    @if ($superieursRemplacables->isNotEmpty())
                        <div class="mb-3 mt-2">
                            <label>Supérieur remplacé (si deux supérieurs sont déjà désignés pour l'entité)</label>
                            <select name="superieur_remplace_id" class="form-control select2">
                                <option value="">Aucun</option>
                                @foreach ($superieursRemplacables as $titulaire)
                                    <option value="{{ $titulaire->id }}"
                                        {{ old('superieur_remplace_id') == $titulaire->id ? 'selected' : '' }}>
                                        {{ $titulaire->name }} {{ $titulaire->prenom }}
                                        — {{ $titulaire->agence->nom ?? '' }}{{ $titulaire->departement ? ' / ' . $titulaire->departement->nom : '' }}
                                    </option>
                                @endforeach
                            </select>
                        </div>
                    @endif

                    {{-- Rôles attribués dès la création (mêmes règles que la modification). --}}
                    @include('users.partials.roles', [
                        'roles' => $roles,
                        'selection' => old('roles', ['Demandeur']),
                        'creation' => true,
                    ])

                    {{-- Lot G : boutons regroupés et homogènes. --}}
                    <x-actions-formulaire :retour="route('users.index')" />

                </form>

            </div>

        </div>

    </div>

@endsection

@push('scripts')
    <script src="{{ asset('assets/js/users.js') }}"></script>
@endpush

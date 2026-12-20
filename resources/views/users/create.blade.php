@extends('includes.master')

@section('title', 'Créer utilisateur')

@section('content')

    <x-formulaire.carte titre="Créer un utilisateur">

        <form method="POST" action="{{ route('users.store') }}" data-envoi-unique>
            @csrf

            <x-formulaire.erreurs />
            <x-formulaire.mention-requis />

            <x-formulaire.section titre="Identité" lettre="A">
                <div class="row">
                    <x-formulaire.champ nom="name" id="name" label="Nom" requis col="col-md-6">
                        <input type="text" id="name" name="name" maxlength="255" required
                            class="form-control @error('name') is-invalid @enderror" value="{{ old('name') }}">
                    </x-formulaire.champ>

                    <x-formulaire.champ nom="prenom" id="prenom" label="Prénom" requis col="col-md-6">
                        <input type="text" id="prenom" name="prenom" maxlength="255" required
                            class="form-control @error('prenom') is-invalid @enderror" value="{{ old('prenom') }}">
                    </x-formulaire.champ>
                </div>

                <div class="row">
                    <x-formulaire.champ nom="email" id="email" label="Adresse e-mail" requis col="col-12"
                        aide="Identifiant de connexion : une adresse ne peut être utilisée que par un seul compte.">
                        <input type="email" id="email" name="email" maxlength="255" required autocomplete="off" aria-describedby="email_aide"
                            class="form-control @error('email') is-invalid @enderror" value="{{ old('email') }}">
                    </x-formulaire.champ>
                </div>
            </x-formulaire.section>

            {{-- Lot U (U-2, C7) : politique unique ; changement imposé à la première connexion. --}}
            <x-formulaire.section titre="Mot de passe initial" lettre="B"
                aide="L’utilisateur devra le changer à sa première connexion.">
                <div class="row">
                    <x-formulaire.champ nom="password" id="password" label="Mot de passe" requis col="col-md-6"
                        aide="{{ \App\Comptes\PolitiqueMotDePasse::description() }}">
                        <input type="password" id="password" name="password" required aria-describedby="password_aide"
                            minlength="{{ \App\Comptes\PolitiqueMotDePasse::LONGUEUR_MINIMALE }}" autocomplete="new-password"
                            class="form-control @error('password') is-invalid @enderror">
                    </x-formulaire.champ>

                    <x-formulaire.champ nom="password_confirmation" id="password_confirmation" label="Confirmation du mot de passe" requis col="col-md-6">
                        <input type="password" id="password_confirmation" name="password_confirmation" required
                            minlength="{{ \App\Comptes\PolitiqueMotDePasse::LONGUEUR_MINIMALE }}" autocomplete="new-password"
                            class="form-control">
                    </x-formulaire.champ>
                </div>
            </x-formulaire.section>

            <x-formulaire.section titre="Rattachement" lettre="C"
                aide="Agence obligatoire (seuls les comptes d’installation et les comptes techniques déclarés en sont dispensés). Le département doit appartenir à l’agence et le service au département.">
                <div class="row">
                    <x-formulaire.champ nom="agence_id" id="agence_id" label="Agence" requis col="col-md-4">
                        <select id="agence_id" name="agence_id" class="form-control select2" data-placeholder="Sélectionner une agence..." data-recherche="toujours">
                            <option value=""></option>
                            @foreach ($agences as $agence)
                                <option value="{{ $agence->id }}" {{ (string) old('agence_id') === (string) $agence->id ? 'selected' : '' }}>{{ $agence->nom }}</option>
                            @endforeach
                        </select>
                    </x-formulaire.champ>

                    <x-formulaire.champ nom="departement_id" id="departement_id" label="Département" col="col-md-4">
                        <select id="departement_id" name="departement_id" class="form-control select2" data-placeholder="Sélectionner un département..." data-recherche="toujours">
                            <option value=""></option>
                            @foreach ($departements as $dep)
                                <option value="{{ $dep->id }}" {{ (string) old('departement_id') === (string) $dep->id ? 'selected' : '' }}>{{ $dep->nom }}</option>
                            @endforeach
                        </select>
                    </x-formulaire.champ>

                    <x-formulaire.champ nom="service_id" id="service_id" label="Service" col="col-md-4">
                        <select id="service_id" name="service_id" class="form-control select2" data-placeholder="Sélectionner un service..." data-recherche="toujours">
                            <option value=""></option>
                            @foreach ($services as $service)
                                <option value="{{ $service->id }}" {{ (string) old('service_id') === (string) $service->id ? 'selected' : '' }}>{{ $service->nom }}</option>
                            @endforeach
                        </select>
                    </x-formulaire.champ>
                </div>
            </x-formulaire.section>

            <x-formulaire.section titre="Fonction et rôles" lettre="D">
                <div class="form-check mb-2 {{ $errors->has('superieur') ? 'a-erreur' : '' }}">
                    <input class="form-check-input" type="checkbox" name="superieur" value="1" id="superieur"
                        {{ old('superieur', $user->superieur ?? false) ? 'checked' : '' }} aria-describedby="superieur_aide">
                    <label class="form-check-label" for="superieur">Directeur / Supérieur hiérarchique</label>
                    <div class="form-text" id="superieur_aide">Coché : le rôle « Superieur » est attribué automatiquement (désignation tracée) ; décoché : il n’est pas attribué ou il est retiré.</div>
                    @error('superieur')
                        <div class="invalid-feedback d-block" role="alert">{{ $message }}</div>
                    @enderror
                </div>

                @if ($superieursRemplacables->isNotEmpty())
                    <div class="mb-3 mt-2 champ-formulaire">
                        <label for="superieur_remplace_id" class="form-label">Supérieur remplacé (si deux supérieurs sont déjà désignés pour l'entité)</label>
                        <select id="superieur_remplace_id" name="superieur_remplace_id" class="form-control select2">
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
            </x-formulaire.section>

            <x-actions-formulaire :retour="route('users.index')" />

        </form>

    </x-formulaire.carte>

@endsection

@push('scripts')
    <script src="{{ asset('assets/js/users.js') }}"></script>
@endpush

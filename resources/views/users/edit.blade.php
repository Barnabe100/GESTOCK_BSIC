@extends('includes.master')

@section('title', 'Modifier utilisateur')

@section('content')

    <x-formulaire.carte :titre="$profilPersonnel ? 'Modifier mon profil' : 'Modifier utilisateur'">

        <form method="POST" action="{{ route('users.update', $user) }}" autocomplete="off" data-envoi-unique>
            @csrf
            @method('PUT')

            <x-formulaire.erreurs />
            <x-formulaire.mention-requis />

            {{-- Lot U (U-1) : sur sa propre fiche, seuls le nom et le prénom (et son
                 mot de passe) sont modifiables ; e-mail, rattachement et rôles non. --}}
            <x-formulaire.section titre="Identité" lettre="A">
                <div class="row">
                    <x-formulaire.champ nom="name" id="name" label="Nom" requis col="col-md-6">
                        <input type="text" name="name" id="name" maxlength="255" required
                            class="form-control @error('name') is-invalid @enderror" value="{{ old('name', $user->name) }}">
                    </x-formulaire.champ>

                    <x-formulaire.champ nom="prenom" id="prenom" label="Prénom" requis col="col-md-6">
                        <input type="text" name="prenom" id="prenom" maxlength="255" required
                            class="form-control @error('prenom') is-invalid @enderror" value="{{ old('prenom', $user->prenom) }}">
                    </x-formulaire.champ>
                </div>

                <div class="row">
                    @if ($profilPersonnel)
                        {{-- Affichage seul : l'adresse est modifiée par un administrateur. --}}
                        <x-formulaire.champ nom="email" id="email" label="Adresse e-mail" col="col-12"
                            aide="Modifiable uniquement par un administrateur.">
                            <input type="email" id="email" class="form-control champ-impose" value="{{ $user->email }}" disabled aria-describedby="email_aide">
                        </x-formulaire.champ>
                    @else
                        <x-formulaire.champ nom="email" id="email" label="Adresse e-mail" requis col="col-12"
                            aide="Identifiant de connexion : une adresse ne peut être utilisée que par un seul compte.">
                            <input type="email" name="email" id="email" maxlength="255" required aria-describedby="email_aide"
                                class="form-control @error('email') is-invalid @enderror" value="{{ old('email', $user->email) }}">
                        </x-formulaire.champ>
                    @endif
                </div>
            </x-formulaire.section>

            @if (!$profilPersonnel)

                {{-- Lot U (U-7, C2) : option vide (aucun rattachement) et listes
                     dépendantes ; la valeur actuelle est toujours proposée. --}}
                @php($horsRattachement = \App\Comptes\ClassementComptes::horsRattachement($user->email, (int) $user->id))
                <x-formulaire.section titre="Rattachement" lettre="B"
                    :aide="$horsRattachement
                        ? 'Compte d’installation ou compte technique déclaré : le rattachement est facultatif.'
                        : 'Agence obligatoire. Le département doit appartenir à l’agence et le service au département.'">
                    <div class="row">
                        <x-formulaire.champ nom="agence_id" id="agence_id" label="Agence" :requis="! $horsRattachement" col="col-md-4">
                            <select id="agence_id" name="agence_id" class="form-control select2" data-placeholder="Sélectionner une agence..." data-recherche="toujours" @required(! $horsRattachement)>
                                <option value=""></option>
                                @foreach ($agences as $agence)
                                    <option value="{{ $agence->id }}"
                                        {{ (string) old('agence_id', $user->agence_id) === (string) $agence->id ? 'selected' : '' }}>
                                        {{ $agence->nom }}
                                    </option>
                                @endforeach
                            </select>
                        </x-formulaire.champ>

                        <x-formulaire.champ nom="departement_id" id="departement_id" label="Département" col="col-md-4">
                            <select id="departement_id" name="departement_id" class="form-control select2" data-placeholder="Sélectionner un département..." data-recherche="toujours">
                                <option value=""></option>
                                @foreach ($departements as $dep)
                                    <option value="{{ $dep->id }}"
                                        {{ (string) old('departement_id', $user->departement_id) === (string) $dep->id ? 'selected' : '' }}>
                                        {{ $dep->nom }}
                                    </option>
                                @endforeach
                            </select>
                        </x-formulaire.champ>

                        <x-formulaire.champ nom="service_id" id="service_id" label="Service" col="col-md-4">
                            <select id="service_id" name="service_id" class="form-control select2" data-placeholder="Sélectionner un service..." data-recherche="toujours">
                                <option value=""></option>
                                @foreach ($services as $service)
                                    <option value="{{ $service->id }}"
                                        {{ (string) old('service_id', $user->service_id) === (string) $service->id ? 'selected' : '' }}>
                                        {{ $service->nom }}
                                    </option>
                                @endforeach
                            </select>
                        </x-formulaire.champ>
                    </div>
                </x-formulaire.section>

                {{-- Lot U (C8) : affichée selon la capacité qui autorise réellement
                     l'attribution (gerer-utilisateurs). Le marqueur indique que la
                     section est transmise : sans lui, rôles et fonction de
                     supérieur sont conservés. --}}
                @if ($peutGererHabilitations)

                    <input type="hidden" name="habilitations_envoyees" value="1">

                    <x-formulaire.section titre="Fonction et rôles" lettre="C">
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

                        @include('users.partials.roles', [
                            'roles' => $roles,
                            'selection' => old('roles', $user->getRoleNames()->all()),
                            'creation' => false,
                        ])
                    </x-formulaire.section>

                @endif

            @endif

            {{-- Lot U (U-3) : le mot de passe n'est modifié que si la case est
                 cochée ; les champs restent désactivés sinon (aucun remplissage
                 automatique transmis par le navigateur). --}}
            <x-formulaire.section titre="Mot de passe" :lettre="$profilPersonnel ? 'B' : ($peutGererHabilitations ? 'D' : 'C')">
                <div class="form-check mb-2">
                    <input class="form-check-input" type="checkbox" name="changer_mot_de_passe" value="1" id="changer_mot_de_passe"
                        {{ old('changer_mot_de_passe') ? 'checked' : '' }}>
                    <label class="form-check-label" for="changer_mot_de_passe">
                        {{ $profilPersonnel ? 'Changer mon mot de passe' : 'Définir un nouveau mot de passe (changement imposé à la prochaine connexion)' }}
                    </label>
                </div>

                <div id="bloc_mot_de_passe">

                    <div class="alert alert-info">
                        <i class="fas fa-info-circle"></i>
                        {{ \App\Comptes\PolitiqueMotDePasse::description() }}
                    </div>

                    <div class="row">
                        <x-formulaire.champ nom="password" id="password" label="Nouveau mot de passe" requis col="col-md-6">
                            <div class="input-group">
                                <input type="password" name="password" id="password" class="form-control champ-mot-de-passe @error('password') is-invalid @enderror"
                                    minlength="{{ \App\Comptes\PolitiqueMotDePasse::LONGUEUR_MINIMALE }}" autocomplete="new-password">
                                <button type="button" class="btn btn-outline-secondary" aria-label="Afficher ou masquer le mot de passe"
                                    onclick="togglePassword('password','eyeIcon1')">
                                    <i class="fas fa-eye" id="eyeIcon1"></i>
                                </button>
                            </div>
                        </x-formulaire.champ>

                        <x-formulaire.champ nom="password_confirmation" id="password_confirmation" label="Confirmation du mot de passe" requis col="col-md-6">
                            <div class="input-group">
                                <input type="password" name="password_confirmation" id="password_confirmation"
                                    class="form-control champ-mot-de-passe" minlength="{{ \App\Comptes\PolitiqueMotDePasse::LONGUEUR_MINIMALE }}"
                                    autocomplete="new-password">
                                <button type="button" class="btn btn-outline-secondary" aria-label="Afficher ou masquer la confirmation"
                                    onclick="togglePassword('password_confirmation','eyeIcon2')">
                                    <i class="fas fa-eye" id="eyeIcon2"></i>
                                </button>
                            </div>
                        </x-formulaire.champ>
                    </div>
                </div>
            </x-formulaire.section>

            <x-actions-formulaire :retour="$profilPersonnel ? route('mon.profil') : route('users.index')" />

        </form>

    </x-formulaire.carte>
@endsection
@push('scripts')
    <script src="{{ asset('assets/js/users.js') }}"></script>
    <script src="{{ asset('assets/js/passeyes.js') }}"></script>
    <script>
        // Lot U (U-3) : champs du mot de passe actifs seulement si la case est cochée.
        (function () {
            var caseMdp = document.getElementById('changer_mot_de_passe');
            var bloc = document.getElementById('bloc_mot_de_passe');
            function appliquer() {
                var actif = caseMdp.checked;
                bloc.style.display = actif ? '' : 'none';
                document.querySelectorAll('.champ-mot-de-passe').forEach(function (champ) {
                    champ.disabled = !actif;
                    champ.required = actif;
                    if (!actif) { champ.value = ''; }
                });
            }
            caseMdp.addEventListener('change', appliquer);
            appliquer();
        })();
    </script>
@endpush

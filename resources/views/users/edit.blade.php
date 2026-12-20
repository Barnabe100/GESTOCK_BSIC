@extends('includes.master')

@section('title', 'Modifier utilisateur')

@section('content')

    <div class="container-fluid mt-4">

        <div class="card shadow-sm">

            <div class="card-header bg-primary text-white">
                <h5>{{ $profilPersonnel ? 'Modifier mon profil' : 'Modifier utilisateur' }}</h5>
            </div>

            @error('superieur')
                <div class="alert alert-danger">
                    {{ $message }}
                </div>
            @enderror

            <div class="card-body">

                <form method="POST" action="{{ route('users.update', $user) }}" autocomplete="off">
                    @csrf
                    @method('PUT')

                    {{-- Lot U (U-1) : sur sa propre fiche, seuls le nom et le prénom (et son
                         mot de passe) sont modifiables ; e-mail, rattachement et rôles non. --}}
                    <div class="row">

                        <div class="col-md-6 mb-3">
                            <label for="name">Nom</label>
                            <input type="text" name="name" id="name" class="form-control" value="{{ old('name', $user->name) }}" required>
                            @error('name')
                                <div class="alert alert-danger mt-2">{{ $message }}</div>
                            @enderror
                        </div>

                        <div class="col-md-6 mb-3">
                            <label for="prenom">Prénom</label>
                            <input type="text" name="prenom" id="prenom" class="form-control" value="{{ old('prenom', $user->prenom) }}" required>
                            @error('prenom')
                                <div class="alert alert-danger mt-2">{{ $message }}</div>
                            @enderror
                        </div>

                    </div>

                    <div class="row">

                        <div class="col-md-12 mb-3">
                            <label for="email">Email</label>

                            @if ($profilPersonnel)
                                {{-- Affichage seul : l'adresse est modifiée par un administrateur. --}}
                                <input type="email" id="email" class="form-control" value="{{ $user->email }}" disabled>
                            @else
                                <input type="email" name="email" id="email" class="form-control" value="{{ old('email', $user->email) }}" required>
                            @endif

                            @error('email')
                                <div class="alert alert-danger mt-2">
                                    {{ $message }}
                                </div>
                            @enderror
                        </div>

                    </div>

                    @if (!$profilPersonnel)

                        {{-- Lot U (U-7, C2) : option vide (aucun rattachement) et listes
                             dépendantes ; la valeur actuelle est toujours proposée. --}}
                        <div class="row">

                            <div class="col-md-4 mb-3">

                                <label for="agence_id">Agence</label>

                                <select id="agence_id" name="agence_id" class="form-control select2" data-placeholder="Sélectionner une agence...">
                                    <option value=""></option>
                                    @foreach ($agences as $agence)
                                        <option value="{{ $agence->id }}"
                                            {{ (string) old('agence_id', $user->agence_id) === (string) $agence->id ? 'selected' : '' }}>
                                            {{ $agence->nom }}
                                        </option>
                                    @endforeach
                                </select>

                                @error('agence_id')
                                    <div class="alert alert-danger mt-2">{{ $message }}</div>
                                @enderror

                            </div>

                            <div class="col-md-4 mb-3">

                                <label for="departement_id">Département</label>

                                <select id="departement_id" name="departement_id" class="form-control select2" data-placeholder="Sélectionner un département...">
                                    <option value=""></option>
                                    @foreach ($departements as $dep)
                                        <option value="{{ $dep->id }}"
                                            {{ (string) old('departement_id', $user->departement_id) === (string) $dep->id ? 'selected' : '' }}>
                                            {{ $dep->nom }}
                                        </option>
                                    @endforeach
                                </select>

                                @error('departement_id')
                                    <div class="alert alert-danger mt-2">{{ $message }}</div>
                                @enderror

                            </div>

                            <div class="col-md-4 mb-3">

                                <label for="service_id">Service</label>

                                <select id="service_id" name="service_id" class="form-control select2" data-placeholder="Sélectionner un service...">
                                    <option value=""></option>
                                    @foreach ($services as $service)
                                        <option value="{{ $service->id }}"
                                            {{ (string) old('service_id', $user->service_id) === (string) $service->id ? 'selected' : '' }}>
                                            {{ $service->nom }}
                                        </option>
                                    @endforeach
                                </select>

                                @error('service_id')
                                    <div class="alert alert-danger mt-2">{{ $message }}</div>
                                @enderror

                            </div>

                        </div>

                        {{-- Lot U (C8) : affichée selon la capacité qui autorise réellement
                             l'attribution (gerer-utilisateurs). Le marqueur indique que la
                             section est transmise : sans lui, rôles et fonction de
                             supérieur sont conservés. --}}
                        @if ($peutGererHabilitations)

                            <input type="hidden" name="habilitations_envoyees" value="1">

                            <div class="form-check mt-3">

                                <input class="form-check-input" type="checkbox" name="superieur" value="1" id="superieur"
                                    {{ old('superieur', $user->superieur ?? false) ? 'checked' : '' }}>

                                <label class="form-check-label" for="superieur">

                                    Directeur / Supérieur hiérarchique

                                </label>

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

                            <div class="mb-3">

                                <label>Rôles</label>

                                @foreach ($roles as $role)
                                    <div class="form-check">

                                        <input class="form-check-input" type="checkbox" name="roles[]"
                                            value="{{ $role->name }}"
                                            {{ $user->hasRole($role->name) ? 'checked' : '' }}>

                                        <label class="form-check-label">

                                            {{ $role->name }}

                                        </label>

                                    </div>
                                @endforeach

                            </div>

                        @endif

                    @endif

                    {{-- Lot U (U-3) : le mot de passe n'est modifié que si la case est
                         cochée ; les champs restent désactivés sinon (aucun remplissage
                         automatique transmis par le navigateur). --}}
                    <div class="form-check mt-3 mb-2">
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

                            <div class="col-md-6 mb-3">

                                <label for="password">
                                    Nouveau mot de passe
                                </label>

                                <div class="input-group">

                                    <input type="password" name="password" id="password" class="form-control champ-mot-de-passe"
                                        minlength="{{ \App\Comptes\PolitiqueMotDePasse::LONGUEUR_MINIMALE }}" autocomplete="new-password">

                                    <button type="button" class="btn btn-outline-secondary"
                                        onclick="togglePassword('password','eyeIcon1')">

                                        <i class="fas fa-eye" id="eyeIcon1"></i>

                                    </button>

                                </div>

                            </div>

                            <div class="col-md-6 mb-3">

                                <label for="password_confirmation">
                                    Confirmation du mot de passe
                                </label>

                                <div class="input-group">

                                    <input type="password" name="password_confirmation" id="password_confirmation"
                                        class="form-control champ-mot-de-passe" minlength="{{ \App\Comptes\PolitiqueMotDePasse::LONGUEUR_MINIMALE }}"
                                        autocomplete="new-password">

                                    <button type="button" class="btn btn-outline-secondary"
                                        onclick="togglePassword('password_confirmation','eyeIcon2')">

                                        <i class="fas fa-eye" id="eyeIcon2"></i>

                                    </button>

                                </div>

                            </div>

                        </div>

                        @error('password')
                            <div class="alert alert-danger mt-2">

                                {{ $message }}

                            </div>
                        @enderror

                    </div>

                    {{-- Lot G : boutons regroupés et homogènes. --}}
                    <x-actions-formulaire :retour="$profilPersonnel ? route('mon.profil') : route('users.index')" />

                </form>
            </div>
        </div>

        {{-- Accès au journal d'audit : hérité d'un rôle ou attribué à titre individuel
             (administrateur habilité, jamais sur son propre compte, journalisé). --}}
        @can('gererAccesJournalAudit', $user)
            @php($acces = \App\Autorisation\AccesJournalAudit::etat($user))
            <div class="card shadow-sm mt-3" id="acces-journal-audit">
                <div class="card-header bg-light d-flex justify-content-between align-items-center">
                    <h5 class="mb-0"><i class="fas fa-clipboard-list me-2"></i>Accès au journal d’audit</h5>
                    <a href="{{ route('acces-journal-audit.index') }}" class="btn btn-outline-secondary btn-sm">Vue d’ensemble</a>
                </div>
                <div class="card-body">
                    <dl class="row mb-3">
                        <dt class="col-sm-4">Accès hérité d’un rôle</dt>
                        <dd class="col-sm-8" data-acces="role">
                            @if ($acces['roles'] !== [])
                                Oui — @foreach ($acces['roles'] as $r)<span class="badge bg-primary me-1">{{ $r }}</span>@endforeach
                            @else
                                <span class="text-muted">Non</span>
                            @endif
                        </dd>
                        <dt class="col-sm-4">Accès individuel</dt>
                        <dd class="col-sm-8" data-acces="individuel">
                            @if ($acces['directe'])
                                <span class="badge bg-warning text-dark">Accordé à titre individuel</span>
                            @else
                                <span class="text-muted">Non</span>
                            @endif
                        </dd>
                        <dt class="col-sm-4">Accès effectif</dt>
                        <dd class="col-sm-8">{{ $acces['effectif'] ? 'Oui' : 'Non' }}</dd>
                    </dl>

                    @if ($acces['directe'])
                        <form method="POST" action="{{ route('users.acces-journal-audit.retirer', $user) }}"
                            onsubmit="return confirm('Retirer l’accès individuel au journal d’audit ?');">
                            @csrf
                            @method('DELETE')
                            <button type="submit" class="btn btn-outline-danger" data-action="retirer-acces-audit">
                                <i class="fas fa-user-minus me-1"></i>Retirer l’accès individuel
                            </button>
                            @if ($acces['roles'] !== [])
                                <div class="form-text">L’accès hérité du rôle sera conservé.</div>
                            @endif
                        </form>
                    @else
                        <form method="POST" action="{{ route('users.acces-journal-audit.accorder', $user) }}">
                            @csrf
                            <button type="submit" class="btn btn-outline-primary" data-action="accorder-acces-audit">
                                <i class="fas fa-user-plus me-1"></i>Accorder l’accès à titre individuel
                            </button>
                            <div class="form-text">
                                Domaines consultables : ceux des rôles de l’utilisateur ; à défaut, demandes, commandes,
                                inventaires et référentiels. Attribution journalisée.
                            </div>
                        </form>
                    @endif
                </div>
            </div>
        @endcan
    </div>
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

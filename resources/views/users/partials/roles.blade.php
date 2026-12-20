{{--
    Rôles d'un compte (création et modification), mêmes règles des deux côtés :
    - « Superieur » n'est pas proposé ici : il suit la case « Directeur /
      Supérieur hiérarchique » (désignation tracée) ;
    - « SuperAdmin » ne peut être attribué que par un SuperAdmin (contrôle
      serveur UserPolicy ; case désactivée sinon) ;
    - à la création, « Demandeur » est toujours attribué (décision E11).
    Paramètres : $roles (collection), $selection (noms cochés), $creation (bool).
--}}
@php
    $descriptions = [
        'Demandeur' => 'Création et suivi de ses propres demandes',
        'Gestionnaire' => 'Stock, traitement des demandes, préparation et réception des commandes',
        'ValidateurDemande' => 'Validation finale des demandes',
        'ValidateurCommande' => 'Validation et clôture des commandes',
        'ControleurStock' => 'Inventaires : préparation et comptage',
        'ValidateurInventaire' => 'Inventaires : examen et validation',
        'Consultant' => 'Consultation transverse, sans aucune modification',
        'JournalAudit' => 'Consultation du journal d’audit (lecture seule) — aucun accès sans ce rôle',
        'Admin' => 'Administration des comptes et de l’organisation',
        'SuperAdmin' => 'Administration complète de l’application',
    ];
    $peutSuperAdmin = auth()->user()?->hasRole('SuperAdmin');
    $creation = $creation ?? false;
@endphp
<fieldset class="mb-3" id="roles-compte">
    <legend class="fs-6 fw-semibold mb-2">Rôles</legend>
    <div class="row g-2">
        @foreach ($roles->reject(fn ($r) => $r->name === 'Superieur')->sortBy(fn ($r) => array_search($r->name, array_keys($descriptions)) === false ? 99 : array_search($r->name, array_keys($descriptions))) as $role)
            @php
                $verrouille = $creation && $role->name === 'Demandeur';
                $interdit = $role->name === 'SuperAdmin' && ! $peutSuperAdmin;
                $coche = $verrouille || in_array($role->name, $selection, true);
            @endphp
            <div class="col-md-6">
                <div class="form-check border rounded px-3 py-2 h-100 ps-5">
                    <input class="form-check-input" type="checkbox" name="roles[]" value="{{ $role->name }}"
                        id="role_{{ $role->name }}" @checked($coche) @disabled($verrouille || $interdit)>
                    @if ($verrouille)
                        <input type="hidden" name="roles[]" value="Demandeur">
                    @endif
                    <label class="form-check-label" for="role_{{ $role->name }}">
                        <span class="fw-semibold">{{ $role->name }}</span>
                        @isset($descriptions[$role->name])
                            <small class="d-block text-muted">{{ $descriptions[$role->name] }}</small>
                        @endisset
                        @if ($verrouille)
                            <small class="d-block text-muted fst-italic">Attribué à tout nouveau compte.</small>
                        @elseif ($interdit)
                            <small class="d-block text-muted fst-italic">Réservé à l’attribution par un SuperAdmin.</small>
                        @endif
                    </label>
                </div>
            </div>
        @endforeach
    </div>
    @error('roles')
        <div class="text-danger small mt-1">{{ $message }}</div>
    @enderror
    @error('roles.*')
        <div class="text-danger small mt-1">{{ $message }}</div>
    @enderror
    <div class="form-text">Le rôle « Superieur » suit la case « Directeur / Supérieur hiérarchique ». Chaque attribution et chaque retrait de rôle sont enregistrés dans l’historique des rôles.</div>
</fieldset>

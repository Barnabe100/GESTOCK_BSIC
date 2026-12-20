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
        'ExploitantSauvegarde' => 'Sauvegardes : supervision, sauvegardes manuelles, politiques, demandes de restauration',
        'ApprobateurRestauration' => 'Sauvegardes : approbation des restaurations demandées par une autre personne',
        'Admin' => 'Administration des comptes et de l’organisation',
        'SuperAdmin' => 'Administration complète de l’application',
    ];
    $peutSuperAdmin = auth()->user()?->hasRole('SuperAdmin');
    $creation = $creation ?? false;
    // « Superieur » est piloté par la case « Directeur / Supérieur
    // hiérarchique » : jamais proposé ici (comparaison sans casse ni accent).
    $estSuperieur = fn ($nom) => \Illuminate\Support\Str::lower(\Illuminate\Support\Str::ascii((string) $nom)) === 'superieur';
    $rolesProposes = $roles->reject(fn ($r) => $estSuperieur($r->name));
    $journalAuditInstalle = $roles->contains(fn ($r) => $r->name === 'JournalAudit');
@endphp
<fieldset class="mb-3" id="roles-compte">
    <legend class="fs-6 fw-semibold mb-2">Rôles</legend>
    <div class="row g-2">
        @foreach ($rolesProposes->sortBy(fn ($r) => array_search($r->name, array_keys($descriptions)) === false ? 99 : array_search($r->name, array_keys($descriptions))) as $role)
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
    @unless ($journalAuditInstalle)
        <div class="alert alert-warning py-2 mt-2 mb-0" data-role-manquant="JournalAudit">
            Le rôle « JournalAudit » (consultation du journal d’audit) n’est pas installé dans cette base :
            appliquer la migration <code>2026_12_20_000005_creer_le_role_journal_audit</code> puis le seeder des rôles
            (voir la procédure de déploiement).
        </div>
    @endunless
    @error('roles')
        <div class="text-danger small mt-1">{{ $message }}</div>
    @enderror
    @error('roles.*')
        <div class="text-danger small mt-1">{{ $message }}</div>
    @enderror
    <div class="form-text">Le rôle « Superieur » suit la case « Directeur / Supérieur hiérarchique ». Chaque attribution et chaque retrait de rôle sont enregistrés dans l’historique des rôles.</div>
</fieldset>

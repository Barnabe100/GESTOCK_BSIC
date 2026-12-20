{{-- Badge de statut d'une sauvegarde. --}}
@php
    $couleurs = [
        'en_attente' => 'bg-secondary', 'en_cours' => 'bg-info text-dark', 'terminee' => 'bg-warning text-dark',
        'verifiee' => 'bg-success', 'echec' => 'bg-danger', 'corrompue' => 'bg-danger', 'supprimee' => 'bg-dark', 'absente' => 'bg-danger',
    ];
@endphp
<span class="badge {{ $couleurs[$sauvegarde->statut] ?? 'bg-secondary' }}">{{ $sauvegarde->libelleStatut() }}</span>
@if ($sauvegarde->protegee)
    <span class="badge bg-primary" title="{{ $sauvegarde->protection_motif }}"><i class="fas fa-lock" aria-hidden="true"></i> Protégée</span>
@endif

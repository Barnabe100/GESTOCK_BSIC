{{-- Badge de statut d'une demande ou d'une exécution de restauration. --}}
@php
    $couleurs = [
        'en_attente' => 'bg-secondary', 'approuvee' => 'bg-primary', 'refusee' => 'bg-dark', 'annulee' => 'bg-dark',
        'en_cours' => 'bg-info text-dark', 'terminee' => 'bg-success', 'reussie' => 'bg-success',
        'reussie_avec_anomalies' => 'bg-warning text-dark', 'echec' => 'bg-danger',
    ];
@endphp
<span class="badge {{ $couleurs[$objet->statut] ?? 'bg-secondary' }}">{{ $objet->libelleStatut() }}</span>

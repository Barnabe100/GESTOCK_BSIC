{{-- Exécutions de restauration (rapport de contrôles). --}}
@foreach ($executions as $r)
    <div class="border rounded p-2 mb-2">
        <div class="d-flex flex-wrap gap-2 align-items-center">
            <strong>{{ $r->type === 'essai' ? 'Essai' : 'Restauration' }}</strong>
            <code>{{ $r->base_cible }}</code>
            @include('sauvegardes.partials.statut-restauration', ['objet' => $r])
            <span class="text-muted small">{{ $r->demarree_le?->format('d-m-Y H:i') }} → {{ $r->terminee_le?->format('d-m-Y H:i') ?? 'en cours' }}</span>
            @if ($r->reconstitution_declencheurs)
                <span class="badge bg-warning text-dark">Déclencheurs reconstitués</span>
            @endif
            @if ($r->base_supprimee_le)
                <span class="badge bg-secondary">Base d’essai supprimée le {{ $r->base_supprimee_le->format('d-m-Y H:i') }}</span>
            @elseif ($r->base_creee)
                <span class="badge bg-info text-dark">Base conservée</span>
            @endif
        </div>
        @if ($r->erreur)
            <div class="text-danger small mt-1">{{ $r->erreur }}</div>
        @endif
        @php $rapport = $r->rapport ?? []; @endphp
        @foreach (['anomalies' => 'text-danger', 'observations' => 'text-muted'] as $cle => $classe)
            @if (! empty($rapport[$cle]))
                <div class="small mt-1 {{ $classe }}">
                    <strong>{{ $cle === 'anomalies' ? 'Anomalies' : 'Observations (état de la source, reproduit fidèlement)' }} :</strong>
                    <ul class="mb-0">
                        @foreach ($rapport[$cle] as $ligne)
                            <li>{{ \Illuminate\Support\Str::limit($ligne, 300) }}</li>
                        @endforeach
                    </ul>
                </div>
            @endif
        @endforeach
        @if (! empty($rapport['controles']) || ! empty($rapport['controles_prealables']))
            <details class="small mt-1">
                <summary>Détail des contrôles</summary>
                @foreach (array_merge($rapport['controles_prealables'] ?? [], $rapport['controles'] ?? []) as $c)
                    <div class="{{ $c['conforme'] ? '' : (! empty($c['informatif']) ? 'text-muted' : 'text-danger') }}">
                        <i class="fas {{ $c['conforme'] ? 'fa-check text-success' : 'fa-times' }}" aria-hidden="true"></i>
                        {{ $c['controle'] }}@if (! empty($c['detail'])) : {{ \Illuminate\Support\Str::limit($c['detail'], 200) }}@endif
                    </div>
                @endforeach
            </details>
        @endif
    </div>
@endforeach

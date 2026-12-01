<div class="card shadow-sm mb-4">
    <div class="card-header bg-secondary text-white">Vos dernières décisions</div>
    <div class="card-body">
        <table class="table table-bordered table-sm table-empilable mb-0">
            <thead><tr><th>Référence et objet</th><th>Date</th><th>Décision</th><th>Motif</th></tr></thead>
            <tbody>
                @forelse ($decisions as $x)
                    <tr>
                        <td data-label="Référence"><a href="{{ route('demandes.show', $x['ulid']) }}">{{ $x['numero'] }}</a><br><small class="text-muted tronque" title="{{ $x['objet'] }}">{{ $x['objet'] }}</small></td>
                        <td data-label="Date" class="text-nowrap">{{ $x['date']->format('d/m/Y') }}</td>
                        <td data-label="Décision"><span class="badge {{ $x['rejet'] ? 'bg-danger' : 'bg-success' }}">{{ $x['libelle'] }}</span></td>
                        <td data-label="Motif"><span class="tronque" title="{{ $x['motif'] }}">{{ $x['motif'] ?: '—' }}</span></td>
                    </tr>
                @empty
                    <tr><td colspan="4" class="text-center">Aucune décision enregistrée</td></tr>
                @endforelse
            </tbody>
        </table>
        @include('tableaux-de-bord.partials.voir-tout', ['total' => $total, 'affiches' => count($decisions), 'url' => $urlListe])
    </div>
</div>

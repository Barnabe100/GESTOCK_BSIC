<div class="card shadow-sm mb-4">
    <div class="card-header bg-secondary text-white">Vos dernières décisions</div>
    <div class="card-body">
        <div class="table-responsive"><table class="table table-bordered table-sm mb-0">
            <thead><tr><th>Référence et objet</th><th>Date</th><th>Décision</th><th>Motif</th></tr></thead>
            <tbody>
                @forelse ($decisions as $x)
                    <tr>
                        <td><a href="{{ route('demandes.show', $x['ulid']) }}">{{ $x['numero'] }}</a><br><small class="text-muted">{{ $x['objet'] }}</small></td>
                        <td class="text-nowrap">{{ $x['date']->format('d/m/Y') }}</td>
                        <td><span class="badge {{ $x['rejet'] ? 'bg-danger' : 'bg-success' }}">{{ $x['libelle'] }}</span></td>
                        <td>{{ $x['motif'] ?: '—' }}</td>
                    </tr>
                @empty
                    <tr><td colspan="4" class="text-center">Aucune décision enregistrée</td></tr>
                @endforelse
            </tbody>
        </table></div>
    </div>
</div>

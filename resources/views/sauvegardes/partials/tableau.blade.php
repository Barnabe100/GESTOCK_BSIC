{{-- Liste de sauvegardes (tableau de bord et historique). --}}
<div class="table-responsive">
    <table class="table table-bordered table-sm align-middle">
        <thead class="table-light">
            <tr>
                <th>Date</th>
                <th>Type</th>
                <th>Motif ou politique</th>
                <th class="text-end">Taille</th>
                <th>Statut</th>
                <th class="text-nowrap">Actions</th>
            </tr>
        </thead>
        <tbody>
            @forelse ($sauvegardes as $s)
                <tr>
                    <td class="text-nowrap">{{ ($s->terminee_le ?? $s->demarree_le ?? $s->created_at)?->format('d-m-Y H:i') }}</td>
                    <td>{{ $s->type === 'automatique' ? 'Automatique' : 'Manuelle' }}</td>
                    <td>{{ $s->politique?->nom ?? $s->motif ?? '—' }}</td>
                    <td class="text-end text-nowrap">{{ $s->taille ? \App\Sauvegardes\StockageSauvegardes::lisible((int) $s->taille) : '—' }}</td>
                    <td>@include('sauvegardes.partials.statut', ['sauvegarde' => $s])</td>
                    <td class="text-nowrap">
                        <a href="{{ route('sauvegardes.show', $s) }}" class="btn btn-info btn-sm" title="Détail">
                            <i class="fas fa-eye" aria-hidden="true"></i><span class="visually-hidden">Détail</span>
                        </a>
                    </td>
                </tr>
            @empty
                <tr><td colspan="6" class="text-center text-muted">Aucune sauvegarde.</td></tr>
            @endforelse
        </tbody>
    </table>
</div>

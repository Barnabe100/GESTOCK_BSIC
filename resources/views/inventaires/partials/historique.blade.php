{{-- Journal complet de l'inventaire (ajout seul, jamais modifié ni supprimé). --}}
<div class="table-responsive" id="historique-inventaire">
    <table class="table table-sm table-bordered align-middle mb-0">
        <thead class="table-light">
            <tr><th>Date</th><th>Opération</th><th>Article</th><th>Par</th><th>Statut</th><th>Avant</th><th>Après</th><th>Motif</th></tr>
        </thead>
        <tbody>
            @forelse ($inventaire->historique as $e)
                <tr @class(['table-danger' => $e->estUnRejet()])>
                    <td class="text-nowrap">@dateHeure($e->created_at)</td>
                    <td>{{ $e->libelleAction() }}</td>
                    <td>{{ $e->article ?? '' }}</td>
                    <td>{{ $e->auteur ?? '—' }}</td>
                    <td class="text-nowrap">
                        @if ($e->statut_avant && $e->statut_avant !== $e->statut_apres)
                            {{ \App\Models\Inventaire::STATUTS[$e->statut_avant] ?? $e->statut_avant }} →
                        @endif
                        {{ \App\Models\Inventaire::STATUTS[$e->statut_apres] ?? $e->statut_apres }}
                    </td>
                    <td class="small">{{ \App\Models\HistoriqueInventaire::formater($e->valeur_avant) }}</td>
                    <td class="small">{{ \App\Models\HistoriqueInventaire::formater($e->valeur_apres) }}</td>
                    <td class="small">{{ $e->motif }}</td>
                </tr>
            @empty
                <tr><td colspan="8" class="text-muted">Aucun événement.</td></tr>
            @endforelse
        </tbody>
    </table>
</div>

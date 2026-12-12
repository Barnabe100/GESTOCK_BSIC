{{-- Lot C : historique complet des décisions (jamais supprimé ni modifié). --}}
@if ($commande->historique->isNotEmpty())
    <div class="card mt-4 shadow-sm" id="historique-commande">
        <div class="card-header bg-secondary text-white">Historique des décisions</div>
        <div class="card-body">
            <table class="table table-sm table-bordered align-middle mb-0">
                <thead>
                    <tr><th>Date</th><th>Action</th><th>Par</th><th>Statut</th><th>Motif</th></tr>
                </thead>
                <tbody>
                    @foreach ($commande->historique as $evenement)
                        <tr @class(['table-danger' => $evenement->estUnRejet()])>
                            <td class="text-nowrap">@dateHeure($evenement->created_at)</td>
                            <td>{{ $evenement->libelleAction() }}</td>
                            <td>{{ $evenement->auteur ?? '—' }}</td>
                            <td>{{ $evenement->statut_avant }} → {{ $evenement->statut_apres }}</td>
                            <td>{{ $evenement->motif ?? '' }}</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    </div>
@endif

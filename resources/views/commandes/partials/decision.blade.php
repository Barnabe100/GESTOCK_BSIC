{{--
    Lot C (C2) et A3 : motif du rejet en cours et décisions du Validateur
    commande depuis le DÉTAIL. Mêmes contrôles côté serveur que les routes
    (capacité valider-commandes, statut « Prête pour validation », jamais par
    la personne qui a soumis la commande, motif obligatoire, transaction).
--}}
@php
    $peutDecider = auth()->user()->can('valider-commandes')
        && ! $commande->validation
        && $commande->statut === \App\Models\Commande::STATUT_PRETE
        && (int) $commande->soumise_par !== (int) auth()->id();
@endphp

@if ($rejetActif)
    <div class="alert alert-danger mt-3" id="rejet-commande">
        <strong>Motif du rejet (Validateur commande)</strong>
        <hr>
        {{ $rejetActif->motif }}
        <div class="small mt-2">
            Rejet du @dateHeure($rejetActif->created_at) par {{ $rejetActif->auteur ?? '—' }}.
            La commande est revenue « En préparation » : corrigez-la puis soumettez-la à nouveau.
        </div>
    </div>
@endif

@if ($peutDecider)
    <div class="card mt-3 border-primary" id="actions-commande">
        <div class="card-header bg-light"><strong>Actions disponibles</strong>
            <small class="text-muted">· étape : {{ $commande->statut }}</small></div>
        <div class="card-body d-flex flex-wrap gap-2">
            <form action="{{ route('commandes.valider', $commande) }}" method="POST" class="d-inline">
                @csrf
                <button type="button" class="btn btn-success"
                    onclick="confirmAction(this.form, 'Confirmer la validation de cette commande ?')">
                    <i class="fas fa-check"></i> Valider
                </button>
            </form>
            <button type="button" class="btn btn-danger" data-bs-toggle="modal" data-bs-target="#rejetCommandeModal">
                <i class="fas fa-times"></i> Rejeter
            </button>
        </div>
    </div>

    <div class="modal fade" id="rejetCommandeModal" tabindex="-1" aria-hidden="true">
        <div class="modal-dialog">
            <div class="modal-content">
                <div class="modal-header bg-danger text-white">
                    <h5 class="modal-title">Motif du rejet</h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                </div>
                <form action="{{ route('commandes.rejeter', $commande) }}" method="POST">
                    @csrf
                    @method('PUT')
                    <div class="modal-body">
                        <label for="motif-rejet-commande">Veuillez renseigner le motif (obligatoire) :</label>
                        <textarea id="motif-rejet-commande" name="motif_rejet" class="form-control" rows="4" maxlength="1000" required></textarea>
                        <small class="text-muted">La commande retournera « En préparation » au gestionnaire pour correction.</small>
                    </div>
                    <div class="modal-footer">
                        <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Annuler</button>
                        <button class="btn btn-danger">Confirmer le rejet</button>
                    </div>
                </form>
            </div>
        </div>
    </div>
@endif

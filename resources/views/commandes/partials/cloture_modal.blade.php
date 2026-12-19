{{--
    Lot I (E-02, A-18) : solde ou annulation motivée d'une commande validée
    (Validateur commande). Le motif est obligatoire et journalisé ; aucun
    mouvement de stock n'est créé.
--}}
@php
    $solde = $mode === 'solder';
    $idModal = ($solde ? 'solderCommandeModal' : 'annulerCommandeModal');
@endphp
<div class="modal fade" id="{{ $idModal }}" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog">
        <form method="POST" action="{{ route($solde ? 'commandes.solder' : 'commandes.annuler', $commande) }}" class="modal-content">
            @csrf
            @method('PUT')
            <div class="modal-header {{ $solde ? 'bg-warning' : 'bg-danger text-white' }}">
                <h5 class="modal-title">{{ $solde ? 'Solder la commande' : 'Annuler la commande' }} {{ $commande->numero_bon_commande }}</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Fermer"></button>
            </div>
            <div class="modal-body">
                <p class="mb-2">
                    @if ($solde)
                        Le reliquat non reçu ne sera plus réceptionné. Les quantités déjà reçues et le stock ne changent pas.
                    @else
                        Aucune quantité n’a été reçue : la commande est annulée. Aucun mouvement de stock n’est créé.
                    @endif
                </p>
                <label for="motif_cloture_{{ $idModal }}" class="form-label">Motif (obligatoire)</label>
                <textarea id="motif_cloture_{{ $idModal }}" name="motif_cloture" class="form-control" rows="3" maxlength="1000" required></textarea>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Fermer</button>
                <button type="submit" class="btn {{ $solde ? 'btn-warning' : 'btn-danger' }}">{{ $solde ? 'Solder' : 'Annuler la commande' }}</button>
            </div>
        </form>
    </div>
</div>

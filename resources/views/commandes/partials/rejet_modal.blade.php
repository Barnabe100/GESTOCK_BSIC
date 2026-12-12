{{--
    Lots C2 et E3 : fenêtre UNIQUE de rejet d'une commande, utilisée par la
    liste (action renseignée au clic depuis data-url) et par le détail
    (action fixe). Même champ, même route commandes.rejeter, même contrôle
    serveur du motif (CommandeController::rejeter).
--}}
<div class="modal fade" id="rejetCommandeModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog">
        <div class="modal-content">
            <div class="modal-header bg-danger text-white">
                <h5 class="modal-title">Motif du rejet <span id="rejetCommandeNumero">{{ isset($commande) ? $commande->numero_bon_commande : '' }}</span></h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
            </div>
            <form id="formRejetCommande" action="{{ isset($commande) ? route('commandes.rejeter', $commande) : '#' }}" method="POST">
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

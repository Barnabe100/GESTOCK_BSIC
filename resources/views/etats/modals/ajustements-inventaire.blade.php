{{-- C-B : état des ajustements d'inventaire (même fenêtre que les autres états de stock). --}}
<div class="modal fade modal-etat" id="etatAjustementsInventaireModal" tabindex="-1">

    <div class="modal-dialog">

        <div class="modal-content">

            <div class="modal-header bg-primary text-white">

                <h5 class="modal-title">

                    Etat des ajustements d'inventaire

                </h5>

                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal">

                </button>

            </div>

            <div class="modal-body">

                {{-- Lot G : dates de la période sur une même ligne (empilées sur mobile). --}}
                <div class="row">
                    <div class="col-sm-6 mb-3">
                        <label class="form-label">Date début</label>
                        <input type="date" id="date_debut_ajustement" max="{{ date('Y-m-d') }}" class="form-control">
                    </div>
                    <div class="col-sm-6 mb-3">
                        <label class="form-label">Date fin</label>
                        <input type="date" id="date_fin_ajustement" max="{{ date('Y-m-d') }}" class="form-control">
                    </div>
                </div>

            </div>

            <div class="modal-footer justify-content-center gap-2">

                <!-- ANNULER -->

                <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">

                    Annuler

                </button>

                <!-- EXCEL -->

                <form method="POST" action="{{ route('etats.ajustements_inventaire.excel') }}">

                    @csrf

                    <input type="hidden" name="date_debut" id="excel_debut_ajustement">

                    <input type="hidden" name="date_fin" id="excel_fin_ajustement">

                    <button type="submit" class="btn btn-success" onclick="prepareAjustements('excel')">

                        <i class="fas fa-file-excel"></i>

                        Excel

                    </button>

                </form>

                <!-- PDF -->

                <form method="GET" action="{{ route('etats.ajustements_inventaire.pdf') }}" target="_blank" data-visionneuse-pdf
                    data-visionneuse-titre="Etat des ajustements d'inventaire">

                    {{-- @csrf --}}

                    <input type="hidden" name="date_debut" id="pdf_debut_ajustement">

                    <input type="hidden" name="date_fin" id="pdf_fin_ajustement">

                    <button type="submit" class="btn btn-danger" onclick="prepareAjustements('pdf')">

                        <i class="fas fa-file-pdf"></i>

                        PDF

                    </button>

                </form>

            </div>

        </div>

    </div>

</div>

<script>
    // C-B : recopie des dates de la fenêtre dans le formulaire envoyé (Excel ou PDF).
    function prepareAjustements(format) {
        document.getElementById(format + '_debut_ajustement').value = document.getElementById('date_debut_ajustement').value;
        document.getElementById(format + '_fin_ajustement').value = document.getElementById('date_fin_ajustement').value;
    }
</script>

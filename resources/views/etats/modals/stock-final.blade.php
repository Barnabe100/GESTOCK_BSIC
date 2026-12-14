<div class="modal fade modal-etat" id="etatStockFinalModal" tabindex="-1">

    <div class="modal-dialog">

        <div class="modal-content">

            <div class="modal-header bg-primary text-white">

                <h5 class="modal-title">

                    Etat de stock final

                </h5>

                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal">
                </button>

            </div>

            <div class="modal-body">

                {{-- Lot G : dates de la période sur une même ligne (empilées sur mobile). --}}
                <div class="row">
                    <div class="col-sm-6 mb-3">
                        <label class="form-label">Date début</label>
                        <input type="date" id="date_debut_stock_final" max="{{ date('Y-m-d') }}" class="form-control">
                    </div>
                    <div class="col-sm-6 mb-3">
                        <label class="form-label">Date fin</label>
                        <input type="date" id="date_fin_stock_final" max="{{ date('Y-m-d') }}" class="form-control">
                    </div>
                </div>

            </div>

            <div class="modal-footer justify-content-center gap-2">

                <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">

                    Annuler

                </button>

                <form method="POST" action="{{ route('etats.stock_final.excel') }}">

                    @csrf

                    <input type="hidden" name="date_debut" id="excel_debut_stock_final">

                    <input type="hidden" name="date_fin" id="excel_fin_stock_final">

                    <button type="submit" class="btn btn-success" onclick="prepareExcelStockFinal()">

                        <i class="fas fa-file-excel"></i>

                        Excel

                    </button>

                </form>

                <form method="GET" action="{{ route('etats.stock_final.pdf') }}" target="_blank" data-visionneuse-pdf
                    data-visionneuse-titre="Etat de stock final">

                    {{-- @csrf --}}

                    <input type="hidden" name="date_debut" id="pdf_debut_stock_final">

                    <input type="hidden" name="date_fin" id="pdf_fin_stock_final">

                    <button type="submit" class="btn btn-danger" onclick="preparePdfStockFinal()">

                        <i class="fas fa-file-pdf"></i>

                        PDF

                    </button>

                </form>

            </div>

        </div>

    </div>

</div>

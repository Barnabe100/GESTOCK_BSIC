<div class="modal fade modal-etat" id="etatDemandesDepartementModal" tabindex="-1">

    <div class="modal-dialog">

        <div class="modal-content">

            <div class="modal-header bg-primary text-white">

                <h5 class="modal-title">

                    Etat des demandes par département

                </h5>

                <button type="button" class="btn-close" data-bs-dismiss="modal">
                </button>

            </div>

            <div class="modal-body">

                <form id="formDemandesDepartement">

                    {{-- Lot G : dates de la période sur une même ligne (empilées sur mobile). --}}
                    <div class="row">
                        <div class="col-sm-6 mb-3">
                            <label class="form-label">Date début</label>
                            <input type="date" name="date_debut" max="{{ date('Y-m-d') }}" class="form-control" required>
                        </div>
                        <div class="col-sm-6 mb-3">
                            <label class="form-label">Date fin</label>
                            <input type="date" name="date_fin" max="{{ date('Y-m-d') }}" class="form-control" required>
                        </div>
                    </div>

                    <div class="mb-3">

                        <label>Département</label>

                        <select id="demande_departement" name="departement_id" class="form-control select2">

                            <option value="">
                                Tous les départements
                            </option>

                            @foreach ($departements as $departement)
                                <option value="{{ $departement->id }}">

                                    {{ $departement->nom }}

                                </option>
                            @endforeach

                        </select>

                    </div>

                </form>

            </div>

            <div class="modal-footer justify-content-center gap-2">

                <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">

                    Annuler

                </button>

                <button type="button" class="btn btn-success" onclick="exportDemandesDepartementExcel()">

                    Excel

                </button>

                <button type="button" class="btn btn-danger" onclick="exportDemandesDepartementPdf()">

                    PDF

                </button>

            </div>

        </div>

    </div>

</div>

<script>
    function exportDemandesDepartementExcel() {

        let params = new URLSearchParams(

            new FormData(

                document.getElementById(
                    'formDemandesDepartement'
                )

            )

        );

        window.location =

            "{{ route('etats.demandes.par_departement.excel') }}"

            +

            '?'

            +

            params.toString();

    }

    function exportDemandesDepartementPdf() {

        let params = new URLSearchParams(

            new FormData(

                document.getElementById(
                    'formDemandesDepartement'
                )

            )

        );

        var url = "{{ route('etats.demandes.par_departement.pdf') }}" + '?' + params.toString();

        // Visionneuse PDF intégrée ; nouvel onglet seulement si elle est indisponible.
        if (window.GestokPdf) {
            GestokPdf.ouvrir(url, {
                titre: 'Etat des demandes par département',
                declencheur: document.getElementById('formDemandesDepartement'),
                // Bouton PDF (hors du formulaire) : désactivé pendant le chargement.
                bouton: document.querySelector('#etatDemandesDepartementModal .modal-footer .btn-danger')
            });
        } else {
            window.open(url, '_blank');
        }

    }
</script>

@push('scripts')
    <script>
        $('#etatDemandesDepartementModal').on(

            'shown.bs.modal',

            function() {

                if (

                    $('#demande_departement')

                    .hasClass(
                        'select2-hidden-accessible'
                    )

                ) {

                    $('#demande_departement')
                        .select2('destroy');

                }

                $('#demande_departement').select2({

                    placeholder: 'Sélectionner ...',

                    allowClear: true,

                    width: '100%',

                    dropdownParent: $('#etatDemandesDepartementModal')

                });

            }

        );
    </script>
@endpush

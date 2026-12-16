{{-- Fenêtre de confirmation avec motif obligatoire (rejet, abandon). --}}
<div class="modal fade" id="{{ $id }}" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog">
        <div class="modal-content">
            <div class="modal-header {{ $entete ?? 'bg-danger text-white' }}">
                <h5 class="modal-title">{{ $titre }}</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Fermer"></button>
            </div>
            <form action="{{ $action }}" method="POST">
                @csrf
                @method('PUT')
                <div class="modal-body">
                    @isset($texte)<p class="small">{{ $texte }}</p>@endisset
                    <label for="{{ $id }}-motif" class="form-label">Motif <span class="text-danger">*</span></label>
                    <textarea id="{{ $id }}-motif" name="{{ $champ }}" class="form-control" rows="4" maxlength="1000" required></textarea>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Annuler</button>
                    <button class="btn {{ $bouton ?? 'btn-danger' }}">{{ $confirmer }}</button>
                </div>
            </form>
        </div>
    </div>
</div>

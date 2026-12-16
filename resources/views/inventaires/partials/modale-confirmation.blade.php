{{-- Fenêtre de confirmation d'une opération sensible (sans saisie). --}}
<div class="modal fade" id="{{ $id }}" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog">
        <div class="modal-content">
            <div class="modal-header {{ $entete ?? 'bg-primary text-white' }}">
                <h5 class="modal-title">{{ $titre }}</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Fermer"></button>
            </div>
            <form action="{{ $action }}" method="POST" class="form-une-fois">
                @csrf
                @method('PUT')
                <div class="modal-body">{!! $corps !!}</div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Annuler</button>
                    <button class="btn {{ $bouton ?? 'btn-primary' }}">{{ $confirmer }}</button>
                </div>
            </form>
        </div>
    </div>
</div>
@include('inventaires.partials.anti-double-clic')

{{-- Motif du dernier rejet, tant que l'inventaire n'est pas à nouveau soumis. --}}
@php
    $dernierRejet = in_array($inventaire->statut, [\App\Models\Inventaire::REJETE, \App\Models\Inventaire::EN_COMPTAGE], true)
        ? $inventaire->historique->whereIn('action', [\App\Inventaires\JournalInventaires::REJET, \App\Inventaires\JournalInventaires::SOUMISSION, \App\Inventaires\JournalInventaires::RESOUMISSION])->last()
        : null;
@endphp
@if ($dernierRejet && $dernierRejet->estUnRejet())
    <div class="alert alert-danger" id="rejet-inventaire">
        <strong>Motif du rejet (validateur)</strong>
        <hr class="my-2">
        <div style="white-space: pre-line">{{ $dernierRejet->motif }}</div>
        <div class="small mt-2">Rejet du @dateHeure($dernierRejet->created_at) par {{ $dernierRejet->auteur ?? '—' }}.
            @if ($inventaire->statut === \App\Models\Inventaire::REJETE) Reprenez le comptage pour corriger puis soumettez à nouveau. @endif
        </div>
    </div>
@endif

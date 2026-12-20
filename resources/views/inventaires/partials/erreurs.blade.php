{{-- Erreurs de validation et détails d'un refus métier (liste d'articles concernés). --}}
{{-- Refonte des formulaires : récapitulatif commun des erreurs (chaque erreur est aussi affichée sous son champ). --}}
<x-formulaire.erreurs />
@if (session('details_refus'))
    <div class="alert alert-warning" id="details-refus">
        <strong>Détail :</strong>
        <ul class="mb-0">
            @foreach (session('details_refus') as $detail)
                <li>{{ $detail }}</li>
            @endforeach
        </ul>
    </div>
@endif

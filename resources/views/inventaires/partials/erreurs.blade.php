{{-- Erreurs de validation et détails d'un refus métier (liste d'articles concernés). --}}
@if ($errors->any())
    <div class="alert alert-danger">
        <ul class="mb-0">
            @foreach ($errors->all() as $erreur)
                <li>{{ $erreur }}</li>
            @endforeach
        </ul>
    </div>
@endif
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

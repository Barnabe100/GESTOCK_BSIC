{{-- Indicateur : même présentation que les cartes historiques du tableau de bord. --}}
<div class="{{ $colonne ?? 'col-md' }} mb-3">
    <div class="card shadow-sm border-0 h-100 {{ $fond }}" @isset($cle) data-indicateur="{{ $cle }}" @endisset>
        <div class="card-body">
            <h6>{{ $titre }}</h6>
            <h2 class="mb-1">{{ $valeur }}</h2>
            @isset($detail)
                <small>{!! $detail !!}</small>
            @endisset
        </div>
    </div>
</div>

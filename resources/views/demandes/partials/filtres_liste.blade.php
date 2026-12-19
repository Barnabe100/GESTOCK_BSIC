{{-- Point 3 : filtres exécutés côté serveur (recherche, statut, période) ; les
     périmètres de consultation restent appliqués par le contrôleur. --}}
@php
    $filtres = $filtres ?? [];
    $statutsConnus = ['En préparation', 'En attente supérieur', 'En attente gestionnaire', 'En attente accord demandeur',
        'En attente validation finale', 'En attente livraison', 'En attente réception demandeur', 'Livrée - Demande clôturée'];
@endphp
<form method="GET" action="{{ $route }}" class="row g-2 align-items-end mb-3" data-filtres="demandes">
    <div class="col-md-4">
        <label class="form-label small mb-1" for="filtre-q">Recherche (numéro ou objet)</label>
        <input type="search" id="filtre-q" name="q" maxlength="100" value="{{ $filtres['q'] ?? '' }}" class="form-control form-control-sm">
    </div>
    <div class="col-md-3">
        <label class="form-label small mb-1" for="filtre-statut">Statut</label>
        <select id="filtre-statut" name="statut" class="form-select form-select-sm">
            <option value="">Tous</option>
            @foreach ($statutsConnus as $s)
                <option value="{{ $s }}" @selected(($filtres['statut'] ?? null) === $s)>{{ $s }}</option>
            @endforeach
        </select>
    </div>
    <div class="col-md-2">
        <label class="form-label small mb-1" for="filtre-du">Du</label>
        <input type="date" id="filtre-du" name="du" value="{{ $filtres['du'] ?? '' }}" class="form-control form-control-sm">
    </div>
    <div class="col-md-2">
        <label class="form-label small mb-1" for="filtre-au">Au</label>
        <input type="date" id="filtre-au" name="au" value="{{ $filtres['au'] ?? '' }}" class="form-control form-control-sm">
    </div>
    <div class="col-md-1 d-flex gap-1">
        <button type="submit" class="btn btn-primary btn-sm" title="Filtrer"><i class="fas fa-filter"></i></button>
        <a href="{{ $route }}" class="btn btn-outline-secondary btn-sm" title="Réinitialiser"><i class="fas fa-times"></i></a>
    </div>
</form>

{{--
    Refonte des formulaires : cadre commun d'une page de formulaire (titre
    explicite, contenu). Usage : <x-formulaire.carte titre="Créer une agence">…</x-formulaire.carte>
--}}
@props(['titre'])
<div class="container-fluid mt-4">
    <div {{ $attributes->merge(['class' => 'card shadow-sm carte-formulaire']) }}>
        <div class="card-header bg-primary text-white">
            <h5 class="mb-0">{{ $titre }}</h5>
        </div>
        <div class="card-body">
            {{ $slot }}
        </div>
    </div>
</div>

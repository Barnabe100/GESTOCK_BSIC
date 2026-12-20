{{--
    Refonte des formulaires : récapitulatif des erreurs de validation, en tête
    du formulaire (chaque erreur est aussi affichée sous son champ).
--}}
@if ($errors->any())
    <div {{ $attributes->merge(['class' => 'alert alert-danger recap-erreurs']) }} role="alert" tabindex="-1" data-recap-erreurs>
        <p class="fw-bold mb-1">
            <i class="fas fa-exclamation-triangle" aria-hidden="true"></i>
            {{ $errors->count() > 1 ? 'Le formulaire contient '.$errors->count().' erreurs à corriger :' : 'Le formulaire contient une erreur à corriger :' }}
        </p>
        <ul class="mb-0">
            @foreach ($errors->all() as $erreur)
                <li>{{ $erreur }}</li>
            @endforeach
        </ul>
    </div>
@endif

{{--
    Refonte : formulaire unique d'une demande (création et modification).
    A. Informations générales — B. Articles demandés — C. Récapitulatif.
    Variables : $demande (null en création), $articles (catalogue), $lignes
    (lignes à afficher, clés conservées), $retour (URL du bouton Retour).
--}}
@php
    $enModification = isset($demande) && $demande !== null;
    // Champ de type date (valeur AAAA-MM-JJ, affichée selon la langue du
    // navigateur) : non modifiable, la date est imposée par le système.
    $dateAffichee = optional(\App\Support\FormatDate::carbon($enModification ? $demande->date : today()))->format('Y-m-d');
    $erreurLignes = $errors->first('lignes');
@endphp

<x-formulaire.erreurs />
<x-formulaire.mention-requis />

@if ($enModification)
    <input type="hidden" name="{{ \App\Formulaires\LignesSaisies::MARQUEUR }}" value="1">
@endif

<x-formulaire.section titre="Informations générales" lettre="A">
    <div class="row">
        <x-formulaire.champ nom="date" id="date_demande" label="Date de la demande" col="col-md-4"
            aide="{{ $enModification ? 'Date d’enregistrement de la demande, fixée par le système.' : 'Date du jour, fixée par le système à l’enregistrement.' }}">
            <input type="date" id="date_demande" class="form-control champ-impose" value="{{ $dateAffichee }}"
                readonly tabindex="-1" aria-readonly="true" aria-describedby="date_demande_aide">
        </x-formulaire.champ>

        <x-formulaire.champ nom="objet" id="objet" label="Objet" requis col="col-md-8"
            aide="Résumé court du besoin (255 caractères au maximum).">
            <input type="text" id="objet" name="objet" maxlength="255" required
                class="form-control @error('objet') is-invalid @enderror"
                value="{{ old('objet', $demande->objet ?? '') }}" aria-describedby="objet_aide">
        </x-formulaire.champ>
    </div>

    <div class="row">
        <x-formulaire.champ nom="description" id="description" label="Description" col="col-12"
            aide="Facultatif : précisions utiles au supérieur et au gestionnaire (5 000 caractères au maximum).">
            <textarea id="description" name="description" rows="3" maxlength="5000"
                class="form-control @error('description') is-invalid @enderror"
                aria-describedby="description_aide">{{ old('description', $demande->description ?? '') }}</textarea>
        </x-formulaire.champ>
    </div>
</x-formulaire.section>

<x-formulaire.section titre="Articles demandés" lettre="B"
    aide="Choisissez les articles du catalogue et la quantité souhaitée. Chaque article ne peut figurer qu’une fois. Les quantités accordées sont fixées ensuite par le gestionnaire ; aucun mouvement de stock n’est effectué à l’enregistrement.">

    <div data-lignes data-prochain-index="{{ \App\Formulaires\LignesSaisies::prochainIndex($lignes) }}"
        data-message-doublon="{{ \App\Demandes\LignesDemande::MESSAGE_DOUBLON }}">

        @if ($erreurLignes)
            <div class="alert alert-danger py-2" role="alert">{{ $erreurLignes }}</div>
        @endif

        <div class="row g-2 lignes-formulaire__entete d-none d-md-flex" aria-hidden="true">
            <div class="col-md-7">Article <span class="marque-requis">*</span></div>
            <div class="col-md-3">Quantité demandée <span class="marque-requis">*</span></div>
            <div class="col-md-2"></div>
        </div>

        <div data-corps-lignes>
            @foreach ($lignes as $cle => $ligne)
                @include('demandes.partials.ligne-formulaire', ['cle' => $cle, 'ligne' => $ligne, 'articles' => $articles])
            @endforeach
        </div>

        <p class="lignes-formulaire__vide {{ count($lignes) ? 'd-none' : '' }}" data-aucune-ligne>
            Aucun article pour le moment.
            {{ $enModification ? 'Une demande doit comporter au moins un article pour être soumise.' : 'Vous pourrez aussi en ajouter plus tard depuis le détail de la demande, avant sa soumission.' }}
        </p>

        <template data-modele-ligne>
            @include('demandes.partials.ligne-formulaire', ['cle' => '__INDEX__', 'ligne' => [], 'articles' => $articles])
        </template>

        <button type="button" class="btn btn-outline-primary mb-3" data-ajouter-ligne>
            <i class="fas fa-plus" aria-hidden="true"></i> Ajouter un article
        </button>
    </div>
</x-formulaire.section>

<x-formulaire.section titre="Récapitulatif" lettre="C">
    <div class="recap-formulaire" aria-live="polite">
        <div class="recap-formulaire__bloc">
            <span class="recap-formulaire__libelle">Nombre d’articles</span>
            <span class="recap-formulaire__valeur" data-recap="nombre">0</span>
        </div>
        <div class="recap-formulaire__bloc">
            <span class="recap-formulaire__libelle">Quantité totale demandée</span>
            <span class="recap-formulaire__valeur" data-recap="quantites">0</span>
        </div>
        <div class="recap-formulaire__bloc">
            <span class="recap-formulaire__libelle">Statut après enregistrement</span>
            <span class="recap-formulaire__valeur">{{ $enModification ? $demande->statut : 'En préparation' }}</span>
        </div>
    </div>
    <ul class="recap-liste" data-recap="liste" aria-label="Articles demandés"></ul>
    <p class="text-muted small mb-2" data-recap="liste-vide">Aucun article sélectionné.</p>
    <p class="text-muted small mb-3">
        <i class="fas fa-info-circle" aria-hidden="true"></i>
        L’enregistrement ne soumet pas la demande : la soumission au supérieur reste une étape distincte, depuis le détail de la demande.
    </p>
</x-formulaire.section>

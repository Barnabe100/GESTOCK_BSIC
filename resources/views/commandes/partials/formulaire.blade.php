{{--
    Refonte : formulaire unique d'une commande (création et modification).
    A. Informations générales — B. Lignes de la commande — C. Récapitulatif.
    Variables : $commande (null en création), $fournisseurs, $articles, $lignes.

    Le montant global est l'ENVELOPPE PLAFOND saisie par l'utilisateur : il
    n'est jamais calculé à partir des lignes ; le total des lignes ne peut pas
    le dépasser (contrôle serveur, rappel à l'écran).
--}}
@php
    $enModification = isset($commande) && $commande !== null;
    $dateValeur = old('date', $enModification
        ? optional(\App\Support\FormatDate::carbon($commande->date))->format('Y-m-d')
        : date('Y-m-d'));
    $fournisseurChoisi = (string) old('fournisseur_id', $commande->fournisseur_id ?? '');
    $erreurLignes = $errors->first('lignes');
@endphp

<x-formulaire.erreurs />
<x-formulaire.mention-requis />

@if ($enModification)
    <input type="hidden" name="{{ \App\Formulaires\LignesSaisies::MARQUEUR }}" value="1">
@endif

<x-formulaire.section titre="Informations générales" lettre="A">
    <div class="row">
        <x-formulaire.champ nom="numero_bon_commande" id="numero_bon_commande" label="N° du bon de commande" requis
            col="col-md-4" aide="Numéro unique : il ne peut pas être utilisé par une autre commande.">
            <input type="text" id="numero_bon_commande" name="numero_bon_commande" maxlength="255" required
                class="form-control @error('numero_bon_commande') is-invalid @enderror"
                value="{{ old('numero_bon_commande', $commande->numero_bon_commande ?? '') }}"
                aria-describedby="numero_bon_commande_aide">
        </x-formulaire.champ>

        <x-formulaire.champ nom="date" id="date_commande" label="Date de la commande" requis col="col-md-4"
            aide="Jamais postérieure à aujourd’hui.">
            <input type="date" id="date_commande" name="date" max="{{ date('Y-m-d') }}" required
                class="form-control @error('date') is-invalid @enderror" value="{{ $dateValeur }}"
                aria-describedby="date_commande_aide">
        </x-formulaire.champ>

        <x-formulaire.champ nom="num_facture_proforma" id="num_facture_proforma" label="N° de la facture proforma" requis
            col="col-md-4">
            <input type="text" id="num_facture_proforma" name="num_facture_proforma" maxlength="255" required
                class="form-control @error('num_facture_proforma') is-invalid @enderror"
                value="{{ old('num_facture_proforma', $commande->num_facture_proforma ?? '') }}">
        </x-formulaire.champ>
    </div>

    <div class="row">
        <x-formulaire.champ nom="fournisseur_id" id="fournisseur_id" label="Fournisseur" requis col="col-12">
            <select id="fournisseur_id" name="fournisseur_id" required class="form-control select2"
                data-placeholder="Sélectionner un fournisseur..." data-recherche="toujours">
                <option value=""></option>
                @foreach ($fournisseurs as $f)
                    <option value="{{ $f->id }}" @selected($fournisseurChoisi !== '' && $fournisseurChoisi === (string) $f->id)>{{ $f->nom }}</option>
                @endforeach
            </select>
        </x-formulaire.champ>
    </div>

    <div class="row">
        <x-formulaire.champ nom="libelle" id="libelle" label="Libellé" requis col="col-md-7">
            <input type="text" id="libelle" name="libelle" maxlength="255" required
                class="form-control @error('libelle') is-invalid @enderror"
                value="{{ old('libelle', $commande->libelle ?? '') }}">
        </x-formulaire.champ>

        <x-formulaire.champ nom="montant" id="montant" label="Montant global (plafond)" requis col="col-md-5"
            aide="Enveloppe maximale saisie par vous, jamais calculée à partir des lignes. Le total des lignes ne peut pas la dépasser ; il doit l’égaler pour soumettre la commande.">
            <input type="number" id="montant" name="montant" min="0" step="0.01" inputmode="decimal" required
                class="form-control @error('montant') is-invalid @enderror"
                value="{{ old('montant', $commande->montant ?? '') }}" aria-describedby="montant_aide">
        </x-formulaire.champ>
    </div>
</x-formulaire.section>

<x-formulaire.section titre="Lignes de la commande" lettre="B"
    aide="Le prix unitaire est proposé à partir du prix de l’article et reste modifiable ; pour un article sans prix enregistré, il est à saisir. Les articles archivés ne peuvent pas être ajoutés. Chaque article ne peut figurer qu’une fois. Aucun mouvement de stock n’est effectué : la réception reste faite par le gestionnaire.">

    <div data-lignes data-avec-prix data-plafond="#montant"
        data-prochain-index="{{ \App\Formulaires\LignesSaisies::prochainIndex($lignes) }}"
        data-message-doublon="{{ \App\Commandes\LignesCommande::MESSAGE_DOUBLON }}">

        @if ($erreurLignes)
            <div class="alert alert-danger py-2" role="alert">{{ $erreurLignes }}</div>
        @endif

        <div class="row g-2 lignes-formulaire__entete d-none d-md-flex" aria-hidden="true">
            <div class="col-md-5">Article <span class="marque-requis">*</span></div>
            <div class="col-md-2">Quantité <span class="marque-requis">*</span></div>
            <div class="col-md-2">Prix unitaire <span class="marque-requis">*</span></div>
            <div class="col-md-2 text-end">Montant de la ligne</div>
            <div class="col-md-1"></div>
        </div>

        <div data-corps-lignes>
            @foreach ($lignes as $cle => $ligne)
                @include('commandes.partials.ligne-formulaire', ['cle' => $cle, 'ligne' => $ligne, 'articles' => $articles])
            @endforeach
        </div>

        <p class="lignes-formulaire__vide {{ count($lignes) ? 'd-none' : '' }}" data-aucune-ligne>
            Aucune ligne pour le moment. Une commande doit comporter au moins une ligne pour être soumise.
        </p>

        <template data-modele-ligne>
            @include('commandes.partials.ligne-formulaire', ['cle' => '__INDEX__', 'ligne' => [], 'articles' => $articles])
        </template>

        <button type="button" class="btn btn-outline-primary mb-3" data-ajouter-ligne>
            <i class="fas fa-plus" aria-hidden="true"></i> Ajouter une ligne
        </button>
    </div>
</x-formulaire.section>

<x-formulaire.section titre="Récapitulatif" lettre="C">
    <div class="recap-formulaire" aria-live="polite">
        <div class="recap-formulaire__bloc">
            <span class="recap-formulaire__libelle">Nombre de lignes</span>
            <span class="recap-formulaire__valeur" data-recap="nombre">0</span>
        </div>
        <div class="recap-formulaire__bloc">
            <span class="recap-formulaire__libelle">Quantité totale</span>
            <span class="recap-formulaire__valeur" data-recap="quantites">0</span>
        </div>
        <div class="recap-formulaire__bloc">
            <span class="recap-formulaire__libelle">Total des lignes</span>
            <span class="recap-formulaire__valeur" data-recap="total">0,00</span>
        </div>
        <div class="recap-formulaire__bloc">
            <span class="recap-formulaire__libelle">Montant global (plafond saisi)</span>
            <span class="recap-formulaire__valeur" data-recap="plafond">—</span>
        </div>
        <div class="recap-formulaire__bloc" data-recap-bloc="reste">
            <span class="recap-formulaire__libelle">Reste à répartir</span>
            <span class="recap-formulaire__valeur" data-recap="reste">0,00</span>
        </div>
    </div>
    <div class="alert alert-danger d-none" role="alert" data-alerte-plafond>
        <i class="fas fa-exclamation-triangle" aria-hidden="true"></i>
        Montant dépassé : le total des lignes dépasse le montant global de la commande. Réduisez les lignes ou corrigez le montant global.
    </div>
    <ul class="recap-liste" data-recap="liste" aria-label="Lignes de la commande"></ul>
    <p class="text-muted small mb-2" data-recap="liste-vide">Aucune ligne saisie.</p>
    <p class="text-muted small mb-3">
        <i class="fas fa-info-circle" aria-hidden="true"></i>
        Statut après enregistrement : « {{ $enModification ? $commande->statut : 'En préparation' }} ». La soumission, la validation (validateur des commandes) et la réception (gestionnaire) restent des étapes distinctes.
    </p>
</x-formulaire.section>

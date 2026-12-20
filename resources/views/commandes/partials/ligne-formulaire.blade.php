{{--
    Refonte : une ligne de commande (article, quantité, prix unitaire,
    montant de la ligne). $cle : clé de la ligne (« __INDEX__ » dans le
    modèle d'ajout) ; $ligne : ['article_id', 'quantite', 'prix_unitaire'] ;
    $articles : articles proposés (data-prix : prix de l'article).
--}}
@php
    $base = 'lignes_'.$cle;
    $modele = $cle === '__INDEX__';
    $erreurArticle = $modele ? null : $errors->first("lignes.$cle.article_id");
    $erreurQuantite = $modele ? null : $errors->first("lignes.$cle.quantite");
    $erreurPrix = $modele ? null : $errors->first("lignes.$cle.prix_unitaire");
    $choisi = (string) ($ligne['article_id'] ?? '');
    $valeur = fn ($champ) => is_scalar($ligne[$champ] ?? null) ? $ligne[$champ] : '';
@endphp
<div class="ligne-formulaire row g-2 align-items-start" data-ligne>
    <div class="col-12 col-md-5 {{ $erreurArticle ? 'a-erreur' : '' }}">
        <label for="{{ $base }}_article_id" class="form-label etiquette-ligne">Article <span class="marque-requis" aria-hidden="true">*</span></label>
        <select id="{{ $base }}_article_id" name="lignes[{{ $cle }}][article_id]" class="form-control article-select2"
            data-champ="article" data-placeholder="Rechercher un article..." data-recherche="toujours"
            @if ($erreurArticle) aria-invalid="true" aria-describedby="{{ $base }}_article_id_erreur" @endif>
            <option value=""></option>
            @foreach ($articles as $article)
                <option value="{{ $article->id }}" data-prix="{{ $article->prix_unitaire }}"
                    @selected($choisi !== '' && $choisi === (string) $article->id)>{{ $article->libelle }}</option>
            @endforeach
        </select>
        <div class="invalid-feedback d-none" data-erreur-doublon role="alert"></div>
        @if ($erreurArticle)
            <div id="{{ $base }}_article_id_erreur" class="invalid-feedback d-block" role="alert">{{ $erreurArticle }}</div>
        @endif
    </div>
    <div class="col-6 col-md-2 {{ $erreurQuantite ? 'a-erreur' : '' }}">
        <label for="{{ $base }}_quantite" class="form-label etiquette-ligne">Quantité <span class="marque-requis" aria-hidden="true">*</span></label>
        <input type="number" id="{{ $base }}_quantite" name="lignes[{{ $cle }}][quantite]" min="1" step="1" inputmode="numeric"
            class="form-control @if ($erreurQuantite) is-invalid @endif" data-champ="quantite" placeholder="Quantité"
            value="{{ $valeur('quantite') }}"
            @if ($erreurQuantite) aria-invalid="true" aria-describedby="{{ $base }}_quantite_erreur" @endif>
        @if ($erreurQuantite)
            <div id="{{ $base }}_quantite_erreur" class="invalid-feedback d-block" role="alert">{{ $erreurQuantite }}</div>
        @endif
    </div>
    <div class="col-6 col-md-2 {{ $erreurPrix ? 'a-erreur' : '' }}">
        <label for="{{ $base }}_prix_unitaire" class="form-label etiquette-ligne">Prix unitaire <span class="marque-requis" aria-hidden="true">*</span></label>
        <input type="number" id="{{ $base }}_prix_unitaire" name="lignes[{{ $cle }}][prix_unitaire]" min="0" step="0.01" inputmode="decimal"
            class="form-control @if ($erreurPrix) is-invalid @endif" data-champ="prix" placeholder="Prix"
            value="{{ $valeur('prix_unitaire') }}" data-auto="0"
            @if ($erreurPrix) aria-invalid="true" aria-describedby="{{ $base }}_prix_unitaire_erreur" @endif>
        <div class="form-text d-none" data-aide-prix>Aucun prix enregistré pour cet article : saisissez le prix unitaire.</div>
        @if ($erreurPrix)
            <div id="{{ $base }}_prix_unitaire_erreur" class="invalid-feedback d-block" role="alert">{{ $erreurPrix }}</div>
        @endif
    </div>
    <div class="col-8 col-md-2">
        <span class="form-label etiquette-ligne d-block">Montant de la ligne</span>
        <output class="form-control bg-light montant-ligne" data-champ="montant" aria-live="polite">—</output>
    </div>
    <div class="col-4 col-md-1">
        <span class="form-label etiquette-ligne d-block" aria-hidden="true">&nbsp;</span>
        <button type="button" class="btn btn-outline-danger w-100 ligne-formulaire__retirer" data-retirer-ligne
            title="Retirer cette ligne" aria-label="Retirer cette ligne">
            <i class="fas fa-trash-alt" aria-hidden="true"></i>
        </button>
    </div>
</div>

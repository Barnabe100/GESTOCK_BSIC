@extends('includes.master')

@section('title', 'Modifier le type d\'article')

@section('content')

    <div class="container-fluid mt-4">

        <div class="card shadow-sm">

            <!-- HEADER -->
            <div class="card-header bg-primary text-white">
                <h5 class="mb-0">Modifier le type d'article</h5>
            </div>

            <!-- BODY -->
            <div class="card-body">

                <!-- ERREURS -->
                @if ($errors->any())
                    <div class="alert alert-danger">
                        <ul class="mb-0">
                            @foreach ($errors->all() as $error)
                                <li>{{ $error }}</li>
                            @endforeach
                        </ul>
                    </div>
                @endif

                <!-- FORMULAIRE -->
                <form method="POST" action="{{ route('type-articles.update', $typeArticle->id) }}">

                    @csrf
                    @method('PUT')

                    <!-- LIGNE 1 -->
                    <div class="row">

                        <!-- CODE -->
                        <div class="col-md-6 mb-3">
                            <label class="form-label">Code</label>

                            {{-- Complément E5 : code jamais transformé automatiquement ; verrouillé dès que des
                                 articles portent son préfixe ; un ancien code non conforme se régularise ici,
                                 explicitement (contrôles côté serveur). --}}
                            @php
                                $codeVerrouille = ($codeConforme ?? true) && ($articlesCodifies ?? 0) > 0;
                            @endphp
                            @if (! ($codeConforme ?? true))
                                <div class="alert alert-warning py-2 mb-2" id="code-type-non-conforme">
                                    Code actuel non conforme ({{ \App\Articles\CodificationArticle::raisonNonConformiteType($typeArticle->code) }}) :
                                    aucun article ne peut être codifié avec ce type tant que le code n'est pas régularisé.
                                    Saisissez un code conforme (majuscules, chiffres, tirets intérieurs) puis enregistrez.
                                    @if (($articlesCodifies ?? 0) > 0)
                                        {{ $articlesCodifies }} article(s) garderont leur code actuel.
                                    @endif
                                </div>
                            @endif
                            <input type="text" name="code" class="form-control @if (! $codeVerrouille) text-uppercase @endif @error('code') is-invalid @enderror"
                                value="{{ old('code', $typeArticle->code) }}" required
                                maxlength="{{ max(\App\Articles\CodificationArticle::LONGUEUR_MAX_CODE_TYPE, mb_strlen((string) $typeArticle->code)) }}"
                                @if ($codeVerrouille) readonly @endif>
                            @if ($codeVerrouille)
                                <small class="text-muted" id="code-type-verrouille">Code verrouillé : {{ $articlesCodifies }} article(s) utilisent le préfixe « {{ \App\Articles\CodificationArticle::prefixe($typeArticle) }} ».</small>
                            @else
                                <small class="text-muted">Majuscules, chiffres et tirets intérieurs, sans espace ni underscore.</small>
                            @endif

                            @error('code')
                                <div class="invalid-feedback">
                                    {{ $message }}
                                </div>
                            @enderror
                        </div>

                        <!-- LIBELLE -->
                        <div class="col-md-6 mb-3">
                            <label class="form-label">Libellé</label>

                            <input type="text" name="libelle" class="form-control @error('libelle') is-invalid @enderror"
                                value="{{ old('libelle', $typeArticle->libelle) }}" required>

                            @error('libelle')
                                <div class="invalid-feedback">
                                    {{ $message }}
                                </div>
                            @enderror
                        </div>

                    </div>

                    <!-- LIGNE 2 -->
                    <div class="row">

                        <!-- DESCRIPTION -->
                        <div class="col-md-6 mb-3">

                            <label class="form-label">Description</label>

                            <textarea name="description" rows="3" class="form-control @error('description') is-invalid @enderror">{{ old('description', $typeArticle->description) }}</textarea>

                            @error('description')
                                <div class="invalid-feedback">
                                    {{ $message }}
                                </div>
                            @enderror

                        </div>

                    </div>

                    <!-- BOUTONS -->
                    <div style="display: flex; gap: 10px;">

                        <button type="submit" class="btn btn-success">
                            Enregistrer
                        </button>

                        <a href="{{ route('type-articles.index') }}" class="btn btn-secondary">
                            Retour
                        </a>

                    </div>

                </form>

            </div>

        </div>

    </div>

@endsection

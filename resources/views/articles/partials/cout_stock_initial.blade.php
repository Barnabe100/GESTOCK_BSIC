{{--
    R-03 : coût de valorisation du stock initial, distinct du prix actuel de
    la fiche. Correction exceptionnelle réservée à la permission dédiée, avec
    motif obligatoire et journal.
--}}
@php
    $statutCout = \App\Stock\CoutStockInitial::statut($article);
    $corrections = \App\Models\CorrectionCoutStockInitial::where('article_id', $article->id)->orderByDesc('id')->limit(5)->get();
    // Lot G : sans le formulaire de correction (droit absent), l'information occupe toute la ligne.
    $colInfo = auth()->user()?->can(\App\Stock\CoutStockInitial::PERMISSION) ? 'col-md-6' : 'col-md-12';
@endphp
<div class="row">
    <div class="{{ $colInfo }} mb-3">
        <label>Coût du stock initial (valorisation)</label>
        <div class="form-control bg-light">
            @if ($statutCout === \App\Stock\CoutStockInitial::FIGE)
                {{ \App\Etats\FormatEtat::cmup($article->cout_stock_initial === null ? null : (float) $article->cout_stock_initial) }}
                @if ($article->cout_stock_initial !== null) FCFA @endif
                <small class="text-muted">— figé le {{ \App\Etats\FormatEtat::date($article->cout_stock_initial_fige_le) }}</small>
            @elseif ($statutCout === \App\Stock\CoutStockInitial::PROVISOIRE)
                {{ \App\Etats\FormatEtat::cmup($article->prix_unitaire === null ? null : (float) $article->prix_unitaire) }}
                <small class="text-muted">— provisoire : prix actuel, figé au premier mouvement</small>
            @elseif ($statutCout === \App\Stock\CoutStockInitial::A_REGULARISER)
                <span class="badge bg-warning text-dark">À régulariser</span>
                <small class="text-muted">coût historique non déterminable</small>
            @else
                <span class="badge bg-secondary">Sans objet</span>
            @endif
        </div>
    </div>

    @can(\App\Stock\CoutStockInitial::PERMISSION)
        <div class="col-md-6 mb-3">
            <label>Correction exceptionnelle du coût du stock initial</label>
            <form method="POST" action="{{ route('articles.cout_stock_initial.corriger', $article->id) }}" class="border rounded p-2">
                @csrf
                <div class="mb-2">
                    <input type="number" step="0.01" min="0" name="cout_stock_initial" class="form-control"
                        placeholder="Coût unitaire justifié (vide si inconnu)" value="{{ old('cout_stock_initial') }}">
                </div>
                <div class="mb-2">
                    <textarea name="motif" class="form-control" rows="2" required minlength="{{ \App\Stock\CoutStockInitial::MOTIF_MINIMUM }}"
                        placeholder="Motif obligatoire (pièce justificative, décision)">{{ old('motif') }}</textarea>
                    @error('motif') <small class="text-danger">{{ $message }}</small> @enderror
                    @error('cout_stock_initial') <small class="text-danger">{{ $message }}</small> @enderror
                </div>
                <button type="submit" class="btn btn-sm btn-warning">Enregistrer la correction</button>
            </form>
        </div>
    @endcan
</div>

{{-- Décision d'audit : stock initial négatif (donnée antérieure à l'interdiction) à régulariser. --}}
@php
    $regularisations = \App\Models\RegularisationStockInitial::where('article_id', $article->id)->orderByDesc('id')->limit(5)->get();
@endphp
@if ((int) $article->stock_initial < 0)
    <div class="row">
        <div class="{{ $colInfo }} mb-3">
            <label>Stock initial</label>
            <div class="form-control bg-light">
                <span class="badge bg-danger">Négatif : {{ $article->stock_initial }}</span>
                <small class="text-muted">à régulariser (aucune valeur attribuée)</small>
            </div>
        </div>
        @can(\App\Stock\CoutStockInitial::PERMISSION)
            <div class="col-md-6 mb-3">
                <label>Régularisation du stock initial</label>
                <form method="POST" action="{{ route('articles.stock_initial.regulariser', $article->id) }}" class="border rounded p-2">
                    @csrf
                    <div class="mb-2">
                        <input type="number" min="0" step="1" name="stock_initial" class="form-control" required
                            placeholder="Stock initial justifié (positif ou nul)" value="{{ old('stock_initial') }}">
                    </div>
                    <div class="mb-2">
                        <textarea name="motif" class="form-control" rows="2" required minlength="{{ \App\Stock\CoutStockInitial::MOTIF_MINIMUM }}"
                            placeholder="Motif obligatoire (inventaire, pièce justificative)">{{ old('motif') }}</textarea>
                        @error('stock_initial') <small class="text-danger">{{ $message }}</small> @enderror
                    </div>
                    <button type="submit" class="btn btn-sm btn-warning">Enregistrer la régularisation</button>
                </form>
            </div>
        @endcan
    </div>
@endif

@if ($regularisations->isNotEmpty())
    <div class="row">
        <div class="col-12 mb-3">
            <label>Journal des régularisations du stock initial</label>
            <table class="table table-sm table-bordered mb-0">
                <thead>
                    <tr><th>Date</th><th>Ancien stock initial</th><th>Nouveau stock initial</th><th>Motif</th><th>Auteur</th></tr>
                </thead>
                <tbody>
                    @foreach ($regularisations as $r)
                        <tr>
                            <td>{{ \App\Etats\FormatEtat::date($r->created_at) }}</td>
                            <td>{{ $r->ancien_stock_initial }}</td>
                            <td>{{ $r->nouveau_stock_initial }}</td>
                            <td>{{ $r->motif }}</td>
                            <td>{{ $r->auteur }}</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    </div>
@endif

@if ($corrections->isNotEmpty())
    <div class="row">
        <div class="col-12 mb-3">
            <label>Journal des corrections du coût du stock initial</label>
            <table class="table table-sm table-bordered mb-0">
                <thead>
                    <tr><th>Date</th><th>Ancien coût</th><th>Nouveau coût</th><th>Motif</th><th>Auteur</th></tr>
                </thead>
                <tbody>
                    @foreach ($corrections as $c)
                        <tr>
                            <td>{{ \App\Etats\FormatEtat::date($c->created_at) }}</td>
                            <td>{{ \App\Etats\FormatEtat::cmup($c->ancien_cout === null ? null : (float) $c->ancien_cout) }}</td>
                            <td>{{ \App\Etats\FormatEtat::cmup($c->nouveau_cout === null ? null : (float) $c->nouveau_cout) }}</td>
                            <td>{{ $c->motif }}</td>
                            <td>{{ $c->auteur }}</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    </div>
@endif

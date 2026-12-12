{{--
    R-03 : coût de valorisation du stock initial, distinct du prix actuel de
    la fiche. Correction exceptionnelle réservée à la permission dédiée, avec
    motif obligatoire et journal.
--}}
@php
    $statutCout = \App\Stock\CoutStockInitial::statut($article);
    $corrections = \App\Models\CorrectionCoutStockInitial::where('article_id', $article->id)->orderByDesc('id')->limit(5)->get();
@endphp
<div class="row">
    <div class="col-md-6 mb-3">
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

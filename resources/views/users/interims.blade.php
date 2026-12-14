@extends('includes.master')

@section('title', 'Remplaçants temporaires de validation')

@section('content')

    <div class="container-fluid mt-4">

        <div class="card shadow-sm">

            <div class="card-header d-flex justify-content-between align-items-center bg-primary text-white">
                <h5 class="mb-0">Remplaçants temporaires de validation</h5>

                <a href="{{ route('users.index') }}" class="btn btn-light btn-sm">
                    <i class="fas fa-arrow-left"></i> Retour
                </a>
            </div>

            <div class="card-body">

                @if ($errors->any())
                    <div class="alert alert-danger">
                        <ul class="mb-0">
                            @foreach ($errors->all() as $error)
                                <li>{{ $error }}</li>
                            @endforeach
                        </ul>
                    </div>
                @endif

                @if ($aSignaler->isNotEmpty())
                    <div class="alert alert-warning">
                        Entités avec un seul validateur supérieur :
                        @foreach ($aSignaler as $e)
                            <strong>{{ $e['libelle'] }}</strong>
                            ({{ $e['titulaire']->name }} {{ $e['titulaire']->prenom }}{{ $e['interim'] ? ', intérim en vigueur' : '' }}){{ $loop->last ? '.' : ',' }}
                        @endforeach
                    </div>
                @endif

                <p class="text-muted small">
                    Le remplaçant prend la place du validateur remplacé pendant la période : l'entité garde au plus deux
                    validateurs possibles. À la fin de la période, le titulaire retrouve automatiquement sa place.
                </p>

                <form method="POST" action="{{ route('interims.store') }}">
                    @csrf

                    <div class="row">

                        <div class="col-md-6 mb-3">
                            <label>Validateur remplacé (titulaire en fonction)</label>
                            <span class="text-danger">*</span>
                            <select name="remplace_id" id="interim_remplace" class="form-control" required>
                                <option value=""></option>
                                @foreach ($titulaires as $t)
                                    <option value="{{ $t['user']->id }}" {{ old('remplace_id') == $t['user']->id ? 'selected' : '' }}>
                                        {{ $t['user']->name }} {{ $t['user']->prenom }} — {{ $t['entite'] }}
                                    </option>
                                @endforeach
                            </select>
                        </div>

                        <div class="col-md-6 mb-3">
                            <label>Remplaçant (même agence ou même département que le validateur remplacé)</label>
                            <span class="text-danger">*</span>
                            <select name="user_id" id="interim_remplacant" class="form-control" required>
                                <option value=""></option>
                                @foreach ($remplacants as $r)
                                    <option value="{{ $r['user']->id }}" {{ old('user_id') == $r['user']->id ? 'selected' : '' }}>
                                        {{ $r['user']->name }} {{ $r['user']->prenom }} — {{ $r['entite'] }}
                                    </option>
                                @endforeach
                            </select>
                        </div>

                    </div>

                    <div class="row">

                        <div class="col-md-3 mb-3">
                            <label>Du</label>
                            <span class="text-danger">*</span>
                            <input type="date" name="debut_le" class="form-control" required
                                value="{{ old('debut_le', date('Y-m-d')) }}">
                        </div>

                        <div class="col-md-3 mb-3">
                            <label>Au</label>
                            <span class="text-danger">*</span>
                            <input type="date" name="fin_le" class="form-control" required value="{{ old('fin_le') }}">
                        </div>

                        <div class="col-md-6 mb-3">
                            <label>Motif</label>
                            <input type="text" name="motif" class="form-control" value="{{ old('motif') }}">
                        </div>

                    </div>

                    {{-- Lot G : boutons regroupés et homogènes. --}}
                    <x-actions-formulaire :retour="route('users.index')" />

                </form>

                <div class="table-responsive mt-4">
                    <table class="table table-bordered table-striped">

                        <thead style="background-color: #c3c3ee;">
                            <tr>
                                <th>Entité</th>
                                <th>Validateur remplacé</th>
                                <th>Remplaçant</th>
                                <th>Période</th>
                                <th>Motif</th>
                                <th>Désigné par</th>
                                <th>Statut</th>
                                <th>Actions</th>
                            </tr>
                        </thead>

                        <tbody>
                            @forelse ($interims as $i)
                                <tr>
                                    <td>{{ $i->libelleEntite() }}</td>
                                    <td>
                                        @if ($i->remplace)
                                            {{ $i->remplace->name }} {{ $i->remplace->prenom }}
                                        @else
                                            <span class="text-muted">Intérim antérieur (autre entité)</span>
                                        @endif
                                    </td>
                                    <td>{{ $i->remplacant->name ?? '' }} {{ $i->remplacant->prenom ?? '' }}</td>
                                    <td>@dateJour($i->debut_le) – @dateJour($i->fin_le)</td>
                                    <td>{{ $i->motif }}</td>
                                    <td>{{ $i->auteur->name ?? '' }} {{ $i->auteur->prenom ?? '' }}</td>
                                    <td>
                                        @if ($i->revoque_le)
                                            <span class="badge bg-secondary">Révoqué</span>
                                            @if ($i->motif_revocation)
                                                <br><small class="text-muted">{{ $i->motif_revocation }}</small>
                                            @endif
                                        @elseif ($i->estActifOuAVenir() && $i->estInterEntites())
                                            {{-- Décision A : remplacement inter-entités, sans effet, à révoquer. --}}
                                            <span class="badge bg-warning text-dark">Sans effet : inter-entités</span>
                                        @elseif ($i->estEnVigueur())
                                            <span class="badge bg-success">En vigueur</span>
                                        @elseif ($i->fin_le->lt(now()->startOfDay()))
                                            <span class="badge bg-light text-dark">Terminé</span>
                                        @else
                                            <span class="badge bg-info">À venir</span>
                                        @endif
                                    </td>
                                    <td>
                                        @if (!$i->revoque_le && !$i->fin_le->lt(now()->startOfDay()))
                                            <form action="{{ route('interims.revoquer', $i) }}" method="POST"
                                                style="display:inline-block">
                                                @csrf
                                                @method('PATCH')
                                                <button type="button" title="Révoquer" class="btn btn-danger btn-sm"
                                                    onclick="confirmAction(this.form, 'Révoquer ce remplacement ?')">
                                                    <i class="fas fa-ban"></i>
                                                </button>
                                            </form>
                                        @endif
                                    </td>
                                </tr>
                            @empty
                                <tr>
                                    <td colspan="8" class="text-center">Aucun remplacement.</td>
                                </tr>
                            @endforelse
                        </tbody>

                    </table>
                </div>

            </div>
        </div>

    </div>

@endsection

@push('scripts')
    <script>
        // Recherche dans les listes « Validateur remplacé » et « Remplaçant » (Select2, déjà
        // utilisé dans l'application). Les options restent celles calculées par le serveur :
        // la recherche filtre l'affichage, elle n'élargit pas la liste.
        if (window.jQuery && jQuery.fn.select2) {
            jQuery(function($) {
                function normaliser(texte) {
                    return (texte || '').normalize('NFD').replace(/[̀-ͯ]/g, '').toLowerCase();
                }

                // Chaque mot saisi doit figurer dans le libellé, dans n'importe quel ordre
                // (« awa ouedraogo » trouve « OUEDRAOGO Awa »), sans tenir compte des accents.
                function rechercher(params, data) {
                    var saisie = normaliser($.trim(params.term || ''));
                    if (saisie === '') {
                        return data;
                    }
                    if (typeof data.text === 'undefined') {
                        return null;
                    }
                    var libelle = normaliser(data.text);
                    var mots = saisie.split(/\s+/);
                    for (var i = 0; i < mots.length; i++) {
                        if (libelle.indexOf(mots[i]) === -1) {
                            return null;
                        }
                    }
                    return data;
                }

                var langue = {
                    noResults: function() {
                        return 'Aucun résultat ne correspond à votre recherche.';
                    },
                    searching: function() {
                        return 'Recherche…';
                    },
                    removeAllItems: function() {
                        return 'Effacer la sélection';
                    }
                };

                $('#interim_remplace').select2({
                    placeholder: 'Sélectionner ...',
                    allowClear: true,
                    width: '100%',
                    matcher: rechercher,
                    language: langue
                });

                $('#interim_remplacant').select2({
                    placeholder: 'Sélectionner ...',
                    allowClear: true,
                    width: '100%',
                    matcher: rechercher,
                    language: langue
                });

                // Ouverture : le curseur est placé directement dans le champ de recherche.
                $(document).on('select2:open', function(e) {
                    if (e.target.id === 'interim_remplace' || e.target.id === 'interim_remplacant') {
                        var champ = document.querySelector('.select2-container--open .select2-search__field');
                        if (champ) {
                            champ.focus();
                        }
                    }
                });
            });
        }
    </script>
@endpush

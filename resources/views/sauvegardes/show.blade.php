@extends('includes.master')

@section('title', 'Détail de la sauvegarde')

@section('content')
    @php $s = $sauvegarde; @endphp
    <div class="container-fluid mt-4">
        <div class="card shadow-sm">
            <div class="card-header bg-primary text-white">
                <h5 class="mb-0"><i class="fas fa-database" aria-hidden="true"></i> Sauvegarde du {{ ($s->terminee_le ?? $s->created_at)?->format('d-m-Y H:i') }}</h5>
            </div>
            <div class="card-body">
                @include('sauvegardes.partials.onglets')
                <x-formulaire.erreurs />

                <x-formulaire.section titre="Identification" icone="fa-info-circle">
                    <dl class="row mb-0">
                        <dt class="col-sm-3">Identifiant</dt><dd class="col-sm-9"><code>{{ $s->ulid }}</code></dd>
                        <dt class="col-sm-3">Statut</dt><dd class="col-sm-9">@include('sauvegardes.partials.statut', ['sauvegarde' => $s])</dd>
                        <dt class="col-sm-3">Type</dt><dd class="col-sm-9">{{ $s->type === 'automatique' ? 'Automatique ('.($s->politique?->nom ?? 'politique supprimée').')' : 'Manuelle' }}</dd>
                        <dt class="col-sm-3">Motif</dt><dd class="col-sm-9">{{ $s->motif ?? '—' }}</dd>
                        <dt class="col-sm-3">Demandée par</dt><dd class="col-sm-9">{{ $s->demandeur ? trim($s->demandeur->prenom.' '.$s->demandeur->name) : 'Processus technique' }}</dd>
                        <dt class="col-sm-3">Début / fin</dt>
                        <dd class="col-sm-9">{{ $s->demarree_le?->format('d-m-Y H:i:s') ?? '—' }} / {{ $s->terminee_le?->format('d-m-Y H:i:s') ?? '—' }}
                            @if ($s->duree_ms) ({{ number_format($s->duree_ms / 1000, 1, ',', ' ') }} s) @endif</dd>
                        <dt class="col-sm-3">Taille de l’archive</dt><dd class="col-sm-9">{{ $s->taille ? \App\Sauvegardes\StockageSauvegardes::lisible((int) $s->taille) : '—' }}</dd>
                        <dt class="col-sm-3">Empreinte SHA-256</dt><dd class="col-sm-9"><code class="small text-break">{{ $s->sha256 ?? '—' }}</code></dd>
                        <dt class="col-sm-3">Clé</dt><dd class="col-sm-9"><code>{{ $s->cle_id ?? '—' }}</code></dd>
                        <dt class="col-sm-3">Base source</dt><dd class="col-sm-9">{{ $s->base_source ?? '—' }} — {{ $s->version_serveur ?? '' }}</dd>
                        <dt class="col-sm-3">Outil</dt><dd class="col-sm-9">{{ $s->outil ?? '—' }}</dd>
                        <dt class="col-sm-3">Application</dt><dd class="col-sm-9">{{ $s->version_application ?? '—' }} @if ($s->commit) <code>{{ \Illuminate\Support\Str::limit($s->commit, 12, '') }}</code>@endif</dd>
                        <dt class="col-sm-3">Vérifiée</dt>
                        <dd class="col-sm-9">standard : {{ $s->verifiee_standard_le?->format('d-m-Y H:i') ?? 'non' }} — complète : {{ $s->verifiee_complete_le?->format('d-m-Y H:i') ?? 'non' }}</dd>
                        @if ($s->protegee)
                            <dt class="col-sm-3">Protection</dt><dd class="col-sm-9">{{ $s->protection_motif }} ({{ $s->protegee_le?->format('d-m-Y H:i') }})</dd>
                        @endif
                        @if ($s->erreur)
                            <dt class="col-sm-3 text-danger">Erreur</dt><dd class="col-sm-9 text-danger">{{ $s->erreur }}</dd>
                        @endif
                        @if ($s->supprimee_le)
                            <dt class="col-sm-3">Suppression</dt><dd class="col-sm-9">{{ $s->supprimee_le->format('d-m-Y H:i') }} — {{ $s->suppression_motif }}</dd>
                        @endif
                    </dl>
                </x-formulaire.section>

                @if ($s->statut !== \App\Models\Sauvegarde::SUPPRIMEE)
                    <x-formulaire.section titre="Opérations" icone="fa-tools">
                        <div class="d-flex flex-wrap gap-3">
                            @can('verifier-sauvegardes')
                                @if (in_array($s->statut, ['terminee', 'verifiee', 'corrompue'], true))
                                    <form method="POST" action="{{ route('sauvegardes.verifier', $s) }}" class="d-flex gap-1 align-items-center" data-envoi-unique>
                                        @csrf
                                        <label for="niveau" class="visually-hidden">Niveau de vérification</label>
                                        <select id="niveau" name="niveau" class="form-select form-select-sm w-auto">
                                            <option value="standard">Vérification standard</option>
                                            <option value="complete">Vérification complète</option>
                                        </select>
                                        <button type="submit" class="btn btn-outline-primary btn-sm"><i class="fas fa-check-double" aria-hidden="true"></i> Vérifier</button>
                                    </form>
                                @endif
                            @endcan
                            @can('demander-restauration')
                                @if ($s->estExploitable())
                                    <a href="{{ route('sauvegardes.restaurations.create', ['sauvegarde' => $s->ulid]) }}" class="btn btn-outline-warning btn-sm">
                                        <i class="fas fa-undo" aria-hidden="true"></i> Demander une restauration
                                    </a>
                                @endif
                            @endcan
                        </div>

                        @can('proteger-sauvegardes')
                            <form method="POST" action="{{ route('sauvegardes.proteger', $s) }}" class="row g-2 mt-2 align-items-end"
                                onsubmit="return confirm('{{ $s->protegee ? 'Retirer la protection ? La sauvegarde pourra être purgée.' : 'Protéger cette sauvegarde contre la purge ?' }}');">
                                @csrf
                                @method('PATCH')
                                <input type="hidden" name="protegee" value="{{ $s->protegee ? 0 : 1 }}">
                                <x-formulaire.champ nom="motif" id="motif_protection" :label="$s->protegee ? 'Motif du retrait de la protection' : 'Motif de la protection'" requis col="col-md-8">
                                    <input type="text" id="motif_protection" name="motif" maxlength="500" required class="form-control form-control-sm">
                                </x-formulaire.champ>
                                <div class="col-md-4 mb-3">
                                    <button type="submit" class="btn btn-sm {{ $s->protegee ? 'btn-outline-secondary' : 'btn-primary' }}">
                                        <i class="fas {{ $s->protegee ? 'fa-lock-open' : 'fa-lock' }}" aria-hidden="true"></i>
                                        {{ $s->protegee ? 'Retirer la protection' : 'Protéger' }}
                                    </button>
                                </div>
                            </form>
                        @endcan

                        @can('supprimer-sauvegardes')
                            @if (! $s->protegee)
                                <form method="POST" action="{{ route('sauvegardes.destroy', $s) }}" class="row g-2 mt-1 align-items-end"
                                    onsubmit="return confirm('Supprimer définitivement l’archive de cette sauvegarde ? Cette opération est irréversible.');">
                                    @csrf
                                    @method('DELETE')
                                    <x-formulaire.champ nom="motif" id="motif_suppression" label="Motif de la suppression" requis col="col-md-8">
                                        <input type="text" id="motif_suppression" name="motif" maxlength="500" required class="form-control form-control-sm">
                                    </x-formulaire.champ>
                                    <div class="col-md-4 mb-3">
                                        <button type="submit" class="btn btn-danger btn-sm"><i class="fas fa-trash" aria-hidden="true"></i> Supprimer</button>
                                    </div>
                                </form>
                            @endif
                        @endcan
                    </x-formulaire.section>
                @endif

                <h6 class="mt-3">Vérifications</h6>
                <div class="table-responsive">
                    <table class="table table-bordered table-sm align-middle">
                        <thead class="table-light"><tr><th>Date</th><th>Niveau</th><th>Résultat</th><th>Contrôles</th></tr></thead>
                        <tbody>
                            @forelse ($s->verifications as $v)
                                <tr>
                                    <td class="text-nowrap">{{ ($v->terminee_le ?? $v->created_at)?->format('d-m-Y H:i') }}</td>
                                    <td>{{ $v->niveau === 'complete' ? 'Complète' : 'Standard' }}</td>
                                    <td>
                                        <span class="badge {{ ['reussie' => 'bg-success', 'echec' => 'bg-danger'][$v->statut] ?? 'bg-secondary' }}">{{ ['demandee' => 'Demandée', 'en_cours' => 'En cours', 'reussie' => 'Réussie', 'echec' => 'Échec'][$v->statut] ?? $v->statut }}</span>
                                    </td>
                                    <td class="small">
                                        @foreach ($v->details['controles'] ?? [] as $c)
                                            <div class="{{ $c['conforme'] ? '' : 'text-danger' }}">
                                                <i class="fas {{ $c['conforme'] ? 'fa-check text-success' : 'fa-times' }}" aria-hidden="true"></i>
                                                {{ $c['controle'] }}@if (! empty($c['detail'])) : {{ \Illuminate\Support\Str::limit($c['detail'], 200) }}@endif
                                            </div>
                                        @endforeach
                                    </td>
                                </tr>
                            @empty
                                <tr><td colspan="4" class="text-center text-muted">Aucune vérification.</td></tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>

                @if ($restaurations->isNotEmpty())
                    <h6 class="mt-3">Restaurations de cette sauvegarde</h6>
                    @include('sauvegardes.restaurations.partials.executions', ['executions' => $restaurations])
                @endif

                <h6 class="mt-3">Journal</h6>
                <ul class="list-unstyled small">
                    @foreach ($journal as $e)
                        <li><span class="text-muted">{{ $e->created_at->format('d-m-Y H:i:s') }}</span> — {{ $e->libelleAction() }} — {{ $e->auteur }}
                            @if ($resume = \App\Sauvegardes\JournalSauvegardes::resume($e->details)) <span class="text-muted">({{ $resume }})</span>@endif</li>
                    @endforeach
                </ul>

                <a href="{{ route('sauvegardes.historique') }}" class="btn btn-secondary"><i class="fas fa-arrow-left" aria-hidden="true"></i> Retour</a>
            </div>
        </div>
    </div>
@endsection

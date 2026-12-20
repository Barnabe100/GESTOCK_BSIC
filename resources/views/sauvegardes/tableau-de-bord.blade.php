@extends('includes.master')

@section('title', 'Sauvegardes')

@section('content')
    <div class="container-fluid mt-4">
        <div class="card shadow-sm">
            <div class="card-header d-flex align-items-center bg-primary text-white">
                <h5 class="mb-0 me-auto"><i class="fas fa-database" aria-hidden="true"></i> Sauvegardes et restaurations</h5>
            </div>
            <div class="card-body">
                @include('sauvegardes.partials.onglets')

                {{-- Avertissement permanent : stockage local, même disque. --}}
                <div class="alert alert-secondary small" role="note">
                    <i class="fas fa-info-circle" aria-hidden="true"></i>
                    Les sauvegardes sont conservées sur le disque du serveur : elles protègent contre une erreur de manipulation
                    ou une corruption de la base, <strong>pas contre la perte du disque ou du serveur</strong>. Copiez régulièrement
                    les archives et la clé de chiffrement (séparément) sur un support externe.
                </div>

                @php $alertes = $etat['alertes']; $ind = $etat['indicateurs']; @endphp
                @if ($alertes === [])
                    <div class="alert alert-success"><i class="fas fa-check-circle" aria-hidden="true"></i> Aucune alerte : le module fonctionne normalement.</div>
                @else
                    @foreach ($alertes as $alerte)
                        <div class="alert alert-{{ $alerte['niveau'] }} py-2" role="{{ $alerte['niveau'] === 'danger' ? 'alert' : 'status' }}">
                            <strong>{{ $alerte['titre'] }} :</strong> {{ $alerte['message'] }}
                        </div>
                    @endforeach
                @endif

                <div class="row g-3 mb-3">
                    <div class="col-md-3">
                        <div class="border rounded p-3 h-100">
                            <div class="text-muted small">Dernière sauvegarde vérifiée</div>
                            <div class="fs-5">{{ $ind['derniere']?->terminee_le?->format('d-m-Y H:i') ?? 'Aucune' }}</div>
                        </div>
                    </div>
                    <div class="col-md-3">
                        <div class="border rounded p-3 h-100">
                            <div class="text-muted small">Sauvegardes exploitables</div>
                            <div class="fs-5">{{ $ind['exploitables'] }} <small class="text-muted">(minimum {{ $parametres->minimum_verifiees }})</small></div>
                        </div>
                    </div>
                    <div class="col-md-3">
                        <div class="border rounded p-3 h-100">
                            <div class="text-muted small">Espace libre</div>
                            <div class="fs-5">
                                @if ($ind['espace'])
                                    {{ \App\Sauvegardes\StockageSauvegardes::lisible($ind['espace']['libre']) }}
                                    <small class="text-muted">({{ number_format($ind['espace']['pourcent'], 1, ',', ' ') }} %)</small>
                                @else
                                    Inconnu
                                @endif
                            </div>
                        </div>
                    </div>
                    <div class="col-md-3">
                        <div class="border rounded p-3 h-100">
                            <div class="text-muted small">Dernier passage du planificateur</div>
                            <div class="fs-5">{{ $ind['planificateur']?->format('d-m-Y H:i') ?? 'Jamais' }}</div>
                        </div>
                    </div>
                </div>
                <p class="small text-muted">
                    Base : {{ $ind['moteur'] ?? 'inconnue' }} — outil d’export : {{ $ind['outil'] ?? 'indisponible' }}
                    @if ($ind['stockage']) — stockage : <code>{{ $ind['stockage'] }}</code>@endif
                    @if ($ind['en_cours'] > 0) — {{ $ind['en_cours'] }} sauvegarde(s) en attente ou en cours @endif
                </p>

                @can('creer-sauvegardes')
                    <x-formulaire.section titre="Sauvegarde manuelle" icone="fa-plus-circle"
                        aide="La sauvegarde est réalisée par le planificateur au prochain passage (en général dans la minute), puis vérifiée automatiquement.">
                        <form method="POST" action="{{ route('sauvegardes.store') }}" class="row g-2 align-items-end" data-envoi-unique>
                            @csrf
                            <x-formulaire.champ nom="motif" id="motif" label="Motif" col="col-md-7"
                                aide="Obligatoire pour une sauvegarde protégée (exemple : avant une mise à jour).">
                                <input type="text" id="motif" name="motif" maxlength="500" value="{{ old('motif') }}"
                                    class="form-control @error('motif') is-invalid @enderror" aria-describedby="motif_aide">
                            </x-formulaire.champ>
                            <div class="col-md-3 mb-3">
                                <div class="form-check">
                                    <input type="hidden" name="protegee" value="0">
                                    <input class="form-check-input" type="checkbox" id="protegee" name="protegee" value="1" @checked(old('protegee'))>
                                    <label class="form-check-label" for="protegee">Protéger contre la purge</label>
                                </div>
                            </div>
                            <div class="col-md-2 mb-3">
                                <button type="submit" class="btn btn-success w-100"><i class="fas fa-save" aria-hidden="true"></i> Sauvegarder</button>
                            </div>
                        </form>
                    </x-formulaire.section>
                @endcan

                <h6 class="mt-3">Sauvegardes récentes</h6>
                @include('sauvegardes.partials.tableau', ['sauvegardes' => $recentes])
                <a href="{{ route('sauvegardes.historique') }}" class="btn btn-outline-primary btn-sm">Tout l’historique</a>

                <h6 class="mt-4">Restaurations récentes</h6>
                <div class="table-responsive">
                    <table class="table table-bordered table-sm align-middle">
                        <thead class="table-light">
                            <tr><th>Date</th><th>Type</th><th>Base cible</th><th>Sauvegarde</th><th>Résultat</th></tr>
                        </thead>
                        <tbody>
                            @forelse ($restaurations as $r)
                                <tr>
                                    <td>{{ $r->demarree_le?->format('d-m-Y H:i') }}</td>
                                    <td>{{ $r->type === 'essai' ? 'Essai' : 'Demande' }}</td>
                                    <td><code>{{ $r->base_cible }}</code>@if ($r->base_supprimee_le) <small class="text-muted">(supprimée)</small>@endif</td>
                                    <td><a href="{{ route('sauvegardes.show', $r->sauvegarde) }}">{{ $r->sauvegarde->terminee_le?->format('d-m-Y H:i') }}</a></td>
                                    <td>@include('sauvegardes.partials.statut-restauration', ['objet' => $r])</td>
                                </tr>
                            @empty
                                <tr><td colspan="5" class="text-center text-muted">Aucune restauration.</td></tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>

                <h6 class="mt-4">Dernières alertes émises</h6>
                <ul class="list-unstyled small">
                    @forelse ($alertesRecentes as $a)
                        <li><span class="text-muted">{{ $a->created_at->format('d-m-Y H:i') }}</span> — {{ $a->objet_libelle }} : {{ $a->details['message'] ?? '' }}</li>
                    @empty
                        <li class="text-muted">Aucune alerte émise.</li>
                    @endforelse
                </ul>
            </div>
        </div>
    </div>
@endsection

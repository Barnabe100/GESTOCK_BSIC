@extends('includes.master')

@section('title', 'Demande de restauration')

@section('content')
    @php $d = $demande; $moi = auth()->user(); @endphp
    <div class="container-fluid mt-4">
        <div class="card shadow-sm">
            <div class="card-header bg-primary text-white">
                <h5 class="mb-0"><i class="fas fa-database" aria-hidden="true"></i> Restauration vers {{ $d->base_cible }}</h5>
            </div>
            <div class="card-body">
                @include('sauvegardes.partials.onglets')
                <x-formulaire.erreurs />

                <x-formulaire.section titre="Demande" icone="fa-info-circle">
                    <dl class="row mb-0">
                        <dt class="col-sm-3">Statut</dt><dd class="col-sm-9">@include('sauvegardes.partials.statut-restauration', ['objet' => $d])</dd>
                        <dt class="col-sm-3">Base cible (neuve)</dt><dd class="col-sm-9"><code>{{ $d->base_cible }}</code></dd>
                        <dt class="col-sm-3">Sauvegarde</dt>
                        <dd class="col-sm-9"><a href="{{ route('sauvegardes.show', $d->sauvegarde) }}">{{ $d->sauvegarde->terminee_le?->format('d-m-Y H:i') }}</a>
                            @include('sauvegardes.partials.statut', ['sauvegarde' => $d->sauvegarde])</dd>
                        <dt class="col-sm-3">Motif</dt><dd class="col-sm-9">{{ $d->motif }}</dd>
                        <dt class="col-sm-3">Demandeur</dt><dd class="col-sm-9">{{ trim(($d->demandeur?->prenom ?? '').' '.($d->demandeur?->name ?? '')) }} — {{ $d->created_at->format('d-m-Y H:i') }}</dd>
                        <dt class="col-sm-3">Déclencheurs</dt><dd class="col-sm-9">{{ $d->reconstituer_declencheurs ? 'Reconstitution demandée (propriétaire modifié et tracé)' : 'Restaurés avec leur propriétaire d’origine' }}</dd>
                        @if ($d->approbateur)
                            <dt class="col-sm-3">Décision</dt>
                            <dd class="col-sm-9">{{ trim($d->approbateur->prenom.' '.$d->approbateur->name) }} — {{ $d->decision_le?->format('d-m-Y H:i') }}
                                @if ($d->decision_motif) — {{ $d->decision_motif }} @endif</dd>
                        @endif
                    </dl>
                </x-formulaire.section>

                @if ($d->statut === \App\Models\RestaurationDemande::EN_ATTENTE)
                    @can('approuver-restauration')
                        @if ((int) $d->demandeur_id === (int) $moi->id)
                            <div class="alert alert-warning">Vous êtes l’auteur de cette demande : elle doit être approuvée par une autre personne.</div>
                        @else
                            <x-formulaire.section titre="Décision" icone="fa-gavel">
                                <form method="POST" action="{{ route('sauvegardes.restaurations.decider', $d) }}" class="row g-2 align-items-end"
                                    onsubmit="return confirm('Confirmer la décision ?');">
                                    @csrf
                                    @method('PATCH')
                                    <x-formulaire.champ nom="motif" id="motif_decision" label="Motif (obligatoire en cas de refus)" col="col-md-6">
                                        <input type="text" id="motif_decision" name="motif" maxlength="1000" class="form-control">
                                    </x-formulaire.champ>
                                    <div class="col-md-6 mb-3 d-flex gap-2">
                                        <button type="submit" name="decision" value="approuver" class="btn btn-success"><i class="fas fa-check" aria-hidden="true"></i> Approuver</button>
                                        <button type="submit" name="decision" value="refuser" class="btn btn-danger"><i class="fas fa-times" aria-hidden="true"></i> Refuser</button>
                                    </div>
                                </form>
                            </x-formulaire.section>
                        @endif
                    @endcan
                @endif

                @if (in_array($d->statut, ['en_attente', 'approuvee'], true) && (((int) $d->demandeur_id === (int) $moi->id && $moi->can('demander-restauration')) || $moi->can('approuver-restauration')))
                    <form method="POST" action="{{ route('sauvegardes.restaurations.annuler', $d) }}" class="mb-3"
                        onsubmit="return confirm('Annuler cette demande de restauration ?');">
                        @csrf
                        @method('PATCH')
                        <button type="submit" class="btn btn-outline-secondary btn-sm"><i class="fas fa-ban" aria-hidden="true"></i> Annuler la demande</button>
                    </form>
                @endif

                @if ($d->restaurations->isNotEmpty())
                    <h6>Exécution et contrôles</h6>
                    @include('sauvegardes.restaurations.partials.executions', ['executions' => $d->restaurations])
                @elseif ($d->statut === \App\Models\RestaurationDemande::APPROUVEE)
                    <p class="text-muted">Approuvée : en attente d’exécution par le planificateur.</p>
                @endif

                <h6 class="mt-3">Journal</h6>
                <ul class="list-unstyled small">
                    @foreach ($journal as $e)
                        <li><span class="text-muted">{{ $e->created_at->format('d-m-Y H:i:s') }}</span> — {{ $e->libelleAction() }} — {{ $e->auteur }}
                            @if ($resume = \App\Sauvegardes\JournalSauvegardes::resume($e->details)) <span class="text-muted">({{ $resume }})</span>@endif</li>
                    @endforeach
                </ul>

                <a href="{{ route('sauvegardes.restaurations.index') }}" class="btn btn-secondary"><i class="fas fa-arrow-left" aria-hidden="true"></i> Retour</a>
            </div>
        </div>
    </div>
@endsection

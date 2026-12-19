@extends('includes.master')

@section('title', 'Inventaire '.$inventaire->reference)

@section('content')
    @php($I = \App\Models\Inventaire::class)
    <div class="container-fluid mt-4">
        <div class="card shadow-sm">
            <div class="card-header bg-primary text-white d-flex justify-content-between align-items-center flex-wrap gap-2">
                <h5 class="mb-0">Inventaire {{ $inventaire->reference }}</h5>
                @include('inventaires.partials.statut')
            </div>
            <div class="card-body">
                @include('inventaires.partials.erreurs')
                @include('inventaires.partials.dernier-rejet')

                @if ($inventaire->statut === $I::A_VALIDER && $estValidateur && $aParticipe)
                    <div class="alert alert-info"><i class="fas fa-info-circle"></i> Vous avez participé à cet inventaire : sa validation revient à un autre validateur.</div>
                @endif
                @if ($inventaire->statut === $I::EN_COMPTAGE && ! $inventaire->dansLaPeriode())
                    <div class="alert alert-warning">La date du jour est hors de la période de comptage : la saisie est bloquée. Modifiez la période si nécessaire.</div>
                @endif

                @include('inventaires.partials.entete')

                {{-- Zone d'actions : seules les actions autorisées sont affichées. --}}
                @include('partials.zone-actions')
                <div class="zone-actions mb-3" id="actions-inventaire">
                    @if ($peutPiloter)
                        @if ($inventaire->statut === $I::EN_COMPTAGE)
                            <a href="{{ route('inventaires.comptage', $inventaire) }}" class="btn btn-primary"><i class="fas fa-clipboard-list"></i> Saisir le comptage</a>
                            <button type="button" class="btn btn-success" data-bs-toggle="modal" data-bs-target="#modale-soumettre"><i class="fas fa-paper-plane"></i> Soumettre</button>
                        @endif
                        @if ($inventaire->statut === $I::BROUILLON)
                            <button type="button" class="btn btn-primary" data-bs-toggle="modal" data-bs-target="#modale-demarrer"><i class="fas fa-play"></i> Démarrer le comptage</button>
                        @endif
                        @if ($inventaire->statut === $I::REJETE)
                            <button type="button" class="btn btn-primary" data-bs-toggle="modal" data-bs-target="#modale-reprendre"><i class="fas fa-redo"></i> Reprendre le comptage</button>
                        @endif
                        @if ($inventaire->selectionModifiable())
                            <a href="{{ route('inventaires.selection', $inventaire) }}" class="btn btn-outline-primary"><i class="fas fa-plus"></i> Ajouter des articles</a>
                        @endif
                        @if ($inventaire->enteteModifiable())
                            <a href="{{ route('inventaires.edit', $inventaire) }}" class="btn btn-warning"><i class="fas fa-edit"></i> Modifier</a>
                        @endif
                        @if ($inventaire->estAbandonnable())
                            <button type="button" class="btn btn-outline-danger" data-bs-toggle="modal" data-bs-target="#modale-abandonner"><i class="fas fa-ban"></i> Abandonner</button>
                        @endif
                    @endif
                    @if ($peutDecider)
                        <a href="{{ route('inventaires.validation', $inventaire) }}" class="btn btn-success"><i class="fas fa-check-double"></i> Examiner et décider</a>
                    @endif
                    {{-- D-01d : état de l'inventaire (PDF et Excel). --}}
                    <a href="{{ route('inventaires.etat.pdf', $inventaire) }}" class="btn btn-outline-danger" data-action="etat-pdf" target="_blank"><i class="fas fa-file-pdf"></i> État PDF</a>
                    <a href="{{ route('inventaires.etat.excel', $inventaire) }}" class="btn btn-outline-success" data-action="etat-excel"><i class="fas fa-file-excel"></i> État Excel</a>
                    <a href="{{ route('inventaires.index') }}" class="btn btn-secondary"><i class="fas fa-arrow-left"></i> Retour</a>
                </div>

                @include('inventaires.partials.recapitulatif')

                @if ($motifsManquants && in_array($inventaire->statut, [$I::EN_COMPTAGE, $I::A_VALIDER], true))
                    <div class="alert alert-warning" id="motifs-manquants">
                        <strong>Motif d’écart obligatoire</strong> pour tout écart non nul ({{ \App\Inventaires\AnalyseInventaire::MOTIF_ECART_MIN }} caractères au moins) :
                        <ul class="mb-0">@foreach ($motifsManquants as $m)<li>{{ $m }}</li>@endforeach</ul>
                    </div>
                @endif

                <ul class="nav nav-tabs mb-3" role="tablist">
                    <li class="nav-item" role="presentation">
                        <button class="nav-link active" data-bs-toggle="tab" data-bs-target="#onglet-lignes" type="button">Articles et écarts</button>
                    </li>
                    <li class="nav-item" role="presentation">
                        <button class="nav-link" data-bs-toggle="tab" data-bs-target="#onglet-historique" type="button">Historique <span class="badge bg-secondary">{{ $inventaire->historique->count() }}</span></button>
                    </li>
                </ul>
                <div class="tab-content">
                    <div class="tab-pane fade show active" id="onglet-lignes" role="tabpanel">
                        @include('inventaires.partials.lignes', $peutPiloter && $inventaire->selectionModifiable() ? ['actionsLigne' => 'inventaires.partials.action-retirer'] : [])
                    </div>
                    <div class="tab-pane fade" id="onglet-historique" role="tabpanel">
                        @include('inventaires.partials.historique')
                    </div>
                </div>
            </div>
        </div>
    </div>

    @if ($peutPiloter)
        @include('inventaires.partials.modale-confirmation', [
            'id' => 'modale-demarrer', 'titre' => 'Démarrer le comptage', 'action' => route('inventaires.demarrer', $inventaire), 'confirmer' => 'Démarrer',
            'corps' => '<p>Le comptage de '.$recap['total'].' article(s) va commencer. Saisissez chaque quantité <strong>dès que l’article est compté</strong> : le stock théorique est figé à l’instant de la saisie.</p>',
        ])
        @include('inventaires.partials.modale-confirmation', [
            'id' => 'modale-reprendre', 'titre' => 'Reprendre le comptage', 'action' => route('inventaires.reprendre', $inventaire), 'confirmer' => 'Reprendre',
            'corps' => '<p>L’inventaire revient en comptage. Les quantités déjà saisies sont conservées ; une nouvelle saisie constitue un nouveau comptage.</p>',
        ])
        @include('inventaires.partials.modale-confirmation', [
            'id' => 'modale-soumettre', 'titre' => 'Soumettre pour validation', 'action' => route('inventaires.soumettre', $inventaire), 'confirmer' => 'Soumettre', 'bouton' => 'btn-success', 'entete' => 'bg-success text-white',
            'corps' => '<p>'.$recap['comptees'].' article(s) compté(s) sur '.$recap['total'].'.</p>'
                .($motifsManquants ? '<div class="alert alert-danger py-2"><strong>Soumission impossible :</strong> '.count($motifsManquants).' écart(s) sans motif valable. Renseignez-les dans l’écran de comptage.</div>' : '')
                .($recap['non_comptees'] > 0 ? '<div class="alert alert-warning py-2">'.$recap['non_comptees'].' article(s) non compté(s) : ils ne produiront aucun mouvement et le validateur pourra rejeter l’inventaire pour ce motif.</div>' : '')
                .'<p class="mb-0">Après soumission, plus aucune quantité ne peut être modifiée sauf rejet.</p>',
        ])
        @include('inventaires.partials.modale-motif', [
            'id' => 'modale-abandonner', 'titre' => 'Abandonner l’inventaire', 'action' => route('inventaires.abandonner', $inventaire), 'champ' => 'motif_abandon', 'confirmer' => 'Confirmer l’abandon',
            'texte' => 'L’inventaire et ses comptages sont conservés dans l’historique ; aucun mouvement n’est créé ; ses articles sont libérés. Un inventaire abandonné ne peut plus être repris.',
        ])
    @endif
@endsection

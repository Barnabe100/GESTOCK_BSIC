@extends('includes.master')

@section('title', 'Nouvelle demande')

@section('content')

    <div class="container-fluid mt-4">

        <div class="card shadow-sm">

            <div class="card-header bg-primary text-white">
                <h5 class="mb-0">Créer une demande</h5>
            </div>

            <div class="card-body">

                {{-- Refonte : en-tête, articles et récapitulatif sur une seule page,
                     enregistrés en une fois (une seule transaction). --}}
                <form method="POST" action="{{ route('demandes.store') }}" data-envoi-unique>
                    @csrf

                    @include('demandes.partials.formulaire', [
                        'demande' => null,
                        'lignes' => \App\Formulaires\LignesSaisies::aAfficher([['article_id' => '', 'quantite' => '']]),
                    ])

                    <x-actions-formulaire :retour="route('mes.demandes')" libelle="Enregistrer la demande" />

                </form>

            </div>

        </div>

    </div>

@endsection

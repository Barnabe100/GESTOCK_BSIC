@extends('includes.master')

@section('title', 'Nouvelle commande')

@section('content')

    <div class="container-fluid mt-4">

        <div class="card shadow-sm">

            <div class="card-header bg-primary text-white">
                <h5 class="mb-0">Créer une commande</h5>
            </div>

            <div class="card-body">

                {{-- Refonte : en-tête, lignes et récapitulatif sur une seule page,
                     enregistrés en une fois (une seule transaction). --}}
                <form method="POST" action="{{ route('commandes.store') }}" data-envoi-unique>
                    @csrf

                    @include('commandes.partials.formulaire', [
                        'commande' => null,
                        'lignes' => \App\Formulaires\LignesSaisies::aAfficher([['article_id' => '', 'quantite' => '', 'prix_unitaire' => '']]),
                    ])

                    <x-actions-formulaire :retour="route('commandes.index')" libelle="Enregistrer la commande" />

                </form>

            </div>

        </div>

    </div>

@endsection

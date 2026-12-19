@php
    use App\Support\FormatDate;
    $e = $donnees['entete'];
    $t = $donnees['totaux'];
    $date = fn ($d) => $d ? FormatDate::jour($d) : '—';
@endphp
<!DOCTYPE html>
<html lang="fr">

<head>
    <meta charset="utf-8">
    <title>État d’inventaire {{ $e['reference'] }}</title>
    @include('etats.pdf.styles', ['taille' => 8])
</head>

<body>
    {{-- D-01d : état d'un inventaire (instantanés figés à la saisie, ajustements de la validation). --}}
    @include('etats.pdf.entete', ['titre' => 'ÉTAT D’INVENTAIRE '.$e['reference'], 'periode' => 'Comptage du '.$date($e['date_debut']).' au '.$date($e['date_fin'])])

    <table style="margin-bottom: 8px;">
        <tr><th style="width: 16%;">Type</th><td>{{ $e['type'] }}</td><th style="width: 16%;">Statut</th><td>{{ $e['statut'] }}</td></tr>
        <tr><th>Libellé</th><td colspan="3">{{ $e['libelle'] ?? '—' }}</td></tr>
        <tr><th>Créé par</th><td>{{ $e['cree_par'] }}</td><th>Soumis par</th><td>{{ $e['soumis_par'] }} ({{ $date($e['soumis_le']) }})</td></tr>
        <tr><th>Validé par</th><td colspan="3">{{ $e['valide_par'] }} ({{ $date($e['valide_le']) }})</td></tr>
    </table>

    <table>
        <thead>
            <tr>
                <th style="width: 9%;">CODE</th>
                <th>ARTICLE</th>
                <th style="width: 8%;">COMPTAGE</th>
                <th style="width: 8%;">STOCK THÉORIQUE</th>
                <th style="width: 8%;">QUANTITÉ PHYSIQUE</th>
                <th style="width: 6%;">ÉCART</th>
                <th style="width: 8%;">AJUSTEMENT</th>
                <th style="width: 20%;">MOTIF DE L’ÉCART</th>
                <th style="width: 11%;">COMPTÉ PAR</th>
            </tr>
        </thead>
        <tbody>
            @forelse ($donnees['lignes'] as $l)
                <tr>
                    <td>{{ $l['code'] }}</td>
                    <td>{{ $l['libelle'] }}</td>
                    <td>{{ $l['statut'] }}</td>
                    <td style="text-align: right;">{{ $l['theorique'] ?? '—' }}</td>
                    <td style="text-align: right;">{{ $l['physique'] ?? '—' }}</td>
                    <td style="text-align: right;">{{ $l['ecart'] === null ? '—' : ($l['ecart'] > 0 ? '+'.$l['ecart'] : $l['ecart']) }}</td>
                    <td style="text-align: right;">{{ $l['ajustement'] ?? '—' }}</td>
                    <td>{{ $l['motif'] }}</td>
                    <td>{{ $l['compte_par'] ?? '—' }}</td>
                </tr>
            @empty
                <tr><td colspan="9" style="text-align: center;">Aucun article</td></tr>
            @endforelse
        </tbody>
    </table>

    <p style="margin-top: 8px;">
        Articles : {{ $t['articles'] }} · comptés : {{ $t['comptes'] }} · non comptés : {{ $t['non_comptes'] }}
        · surplus : +{{ $t['surplus'] }} · manques : −{{ $t['manques'] }}.
        Les articles non comptés ne produisent aucun mouvement. La valorisation des ajustements figure dans l’état des ajustements d’inventaire (CMUP applicable).
    </p>
</body>

</html>

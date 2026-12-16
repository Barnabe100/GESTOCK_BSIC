@php
    use App\Etats\FormatEtat;
    use App\Etats\Presentation;
    use App\Etats\Classement;
    // C-B : totaux des surplus et des manques séparés (quantités et valeurs).
    $cles = ['qte_surplus', 'qte_manque', 'valeur_surplus', 'valeur_manque'];
    $etat = Presentation::parCategorie($data, $cles, ['date', 'mouvement_id']);
    $partiel = collect($etat['totaux'])->contains(fn ($t) => $t['partiel']);
@endphp
<!DOCTYPE html>
<html>

<head>
    <meta charset="utf-8">
    <title>État des ajustements d'inventaire</title>
    @include('etats.pdf.styles', ['taille' => 8])
</head>

<body>
    @include('etats.pdf.entete', ['titre' => 'ÉTAT DES AJUSTEMENTS D’INVENTAIRE', 'periode' => FormatEtat::periode($dateDebut, $dateFin)])

    <table>
        <thead>
            <tr>
                <th rowspan="2" style="width: 9%;">DATE</th>
                <th rowspan="2" style="width: 11%;">INVENTAIRE</th>
                <th rowspan="2">INTITULÉ</th>
                <th rowspan="2" style="width: 5%;">SENS</th>
                <th colspan="2">QUANTITÉ</th>
                <th rowspan="2" style="width: 8%;">CMUP APPLIQUÉ</th>
                <th colspan="2">VALEUR</th>
                <th rowspan="2" style="width: 18%;">MOTIF DE L’ÉCART</th>
            </tr>
            <tr>
                <th style="width: 7%;">SURPLUS (+)</th>
                <th style="width: 7%;">MANQUE (−)</th>
                <th style="width: 9%;">SURPLUS (+)</th>
                <th style="width: 9%;">MANQUE (−)</th>
            </tr>
        </thead>
        <tbody>
            @if (count($data) == 0)
                <tr class="aucune-donnee">
                    <td colspan="10">AUCUNE DONNÉE DISPONIBLE POUR LA PÉRIODE SÉLECTIONNÉE</td>
                </tr>
            @endif

            @foreach ($etat['groupes'] as $categorie => $groupe)
                <tr class="ligne-categorie">
                    <td colspan="10">CATÉGORIE : {{ Classement::majuscules($categorie) }}</td>
                </tr>
                @foreach ($groupe['lignes'] as $ligne)
                    @php($plus = $ligne['sens'] === '+')
                    <tr>
                        <td class="nowrap">{{ FormatEtat::date($ligne['date']) }}</td>
                        <td class="nowrap">{{ $ligne['reference'] }}</td>
                        <td>{{ $ligne['article'] }}</td>
                        <td>{{ $plus ? '+' : '−' }}</td>
                        <td>{{ $plus ? FormatEtat::quantite($ligne['quantite']) : '' }}</td>
                        <td>{{ $plus ? '' : FormatEtat::quantite($ligne['quantite']) }}</td>
                        <td>{{ FormatEtat::cmup($ligne['cmp']) }}</td>
                        <td>{{ $plus ? FormatEtat::montant($ligne['valeur']) : '' }}</td>
                        <td>{{ $plus ? '' : FormatEtat::montant($ligne['valeur']) }}</td>
                        <td style="text-align: left;">{{ $ligne['motif'] }}</td>
                    </tr>
                @endforeach
                <tr class="ligne-total">
                    <td class="libelle" colspan="4">TOTAL CATÉGORIE {{ Classement::majuscules($categorie) }}</td>
                    <td class="nowrap">{{ Presentation::total($groupe['totaux']['qte_surplus']) }}</td>
                    <td class="nowrap">{{ Presentation::total($groupe['totaux']['qte_manque']) }}</td>
                    <td></td>
                    <td class="nowrap">{{ Presentation::total($groupe['totaux']['valeur_surplus']) }}</td>
                    <td class="nowrap">{{ Presentation::total($groupe['totaux']['valeur_manque']) }}</td>
                    <td></td>
                </tr>
            @endforeach

            @if (count($data))
                <tr class="ligne-total-groupe">
                    <td class="libelle" colspan="4">TOTAL GÉNÉRAL</td>
                    <td class="nowrap">{{ Presentation::total($etat['totaux']['qte_surplus']) }}</td>
                    <td class="nowrap">{{ Presentation::total($etat['totaux']['qte_manque']) }}</td>
                    <td></td>
                    <td class="nowrap">{{ Presentation::total($etat['totaux']['valeur_surplus']) }}</td>
                    <td class="nowrap">{{ Presentation::total($etat['totaux']['valeur_manque']) }}</td>
                    <td></td>
                </tr>
            @endif
        </tbody>
    </table>

    @include('etats.pdf.notes', ['lacunes' => Presentation::lacunes($data), 'totalPartiel' => $partiel])
</body>

</html>

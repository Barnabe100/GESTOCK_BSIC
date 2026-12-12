@php
    use App\Etats\FormatEtat;
    use App\Etats\Presentation;
    use App\Etats\Classement;
    $etat = Presentation::parCategorie($data, ['valeur']);
@endphp
<!DOCTYPE html>
<html>

<head>
    <meta charset="utf-8">
    <title>État de stock final</title>
    @include('etats.pdf.styles', ['taille' => 11, 'fondEntete' => '#ddd'])
</head>

<body>
    @include('etats.pdf.entete', ['titre' => 'ÉTAT DE STOCK FINAL', 'periode' => FormatEtat::periode($dateDebut, $dateFin)])

    <table>
        <thead>
            <tr>
                <th rowspan="2" style="width: 14%;">DATE</th>
                <th rowspan="2">INTITULÉ</th>
                <th colspan="3">STOCK EN FIN DE PÉRIODE</th>
            </tr>
            <tr>
                <th style="width: 13%;">QUANTITÉ</th>
                <th style="width: 15%;">CMUP</th>
                <th style="width: 18%;">VALEUR</th>
            </tr>
        </thead>
        <tbody>
            @if (count($data) == 0)
                <tr class="aucune-donnee">
                    <td colspan="5">AUCUNE DONNÉE DISPONIBLE POUR LA PÉRIODE SÉLECTIONNÉE</td>
                </tr>
            @endif

            @foreach ($etat['groupes'] as $categorie => $groupe)
                <tr class="ligne-categorie">
                    <td colspan="5">CATÉGORIE : {{ Classement::majuscules($categorie) }}</td>
                </tr>
                @foreach ($groupe['lignes'] as $ligne)
                    <tr>
                        <td class="nowrap">{{ FormatEtat::date($ligne['date']) }}</td>
                        <td>{{ $ligne['article'] }}</td>
                        <td>{{ FormatEtat::quantite($ligne['quantite']) }}</td>
                        <td>{{ FormatEtat::cmup($ligne['cmp']) }}</td>
                        <td>{{ FormatEtat::montant($ligne['valeur']) }}</td>
                    </tr>
                @endforeach
                <tr class="ligne-total">
                    <td colspan="4" class="libelle">TOTAL CATÉGORIE {{ Classement::majuscules($categorie) }}</td>
                    <td>{{ Presentation::total($groupe['totaux']['valeur']) }}</td>
                </tr>
            @endforeach

            @if (count($data))
                <tr class="ligne-total-groupe">
                    <td colspan="4" class="libelle">TOTAL GÉNÉRAL</td>
                    <td>{{ Presentation::total($etat['totaux']['valeur']) }}</td>
                </tr>
            @endif
        </tbody>
    </table>

    @include('etats.pdf.notes', ['lacunes' => $lacunes ?? [], 'totalPartiel' => $etat['totaux']['valeur']['partiel'] ?? false])
</body>

</html>

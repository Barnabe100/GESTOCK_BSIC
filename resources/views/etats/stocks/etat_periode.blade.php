@php
    use App\Etats\FormatEtat;
    use App\Etats\Presentation;
    use App\Etats\Classement;
    $etat = Presentation::parCategorie($data);
@endphp
<!DOCTYPE html>
<html>

<head>
    <meta charset="utf-8">
    <title>État des stocks en quantité</title>
    @include('etats.pdf.styles', ['taille' => 11, 'fondEntete' => '#ddd'])
</head>

<body>
    @include('etats.pdf.entete', ['titre' => 'ÉTAT DES STOCKS EN QUANTITÉ', 'periode' => FormatEtat::periode($dateDebut, $dateFin)])

    <table>
        <thead>
            <tr>
                <th>INTITULÉ</th>
                <th style="width: 16%;">STOCK EN DÉBUT DE PÉRIODE</th>
                <th style="width: 16%;">ENTRÉE DE LA PÉRIODE</th>
                <th style="width: 16%;">SORTIE DE LA PÉRIODE</th>
                <th style="width: 16%;">STOCK EN FIN DE PÉRIODE</th>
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
                        <td>{{ $ligne['article'] }}</td>
                        <td>{{ FormatEtat::quantite($ligne['stock_debut']) }}</td>
                        <td>{{ FormatEtat::quantite($ligne['entrees']) }}</td>
                        <td>{{ FormatEtat::quantite($ligne['sorties']) }}</td>
                        <td>{{ FormatEtat::quantite($ligne['stock_fin']) }}</td>
                    </tr>
                @endforeach
            @endforeach
        </tbody>
    </table>
</body>

</html>

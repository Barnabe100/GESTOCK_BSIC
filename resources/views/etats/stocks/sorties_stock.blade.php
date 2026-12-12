@php
    use App\Etats\FormatEtat;
    use App\Etats\Presentation;
    use App\Etats\Classement;
    $etat = Presentation::parCategorie($data, ['valeur'], ['date', 'mouvement_id']);
@endphp
<!DOCTYPE html>
<html>

<head>
    <meta charset="utf-8">
    <title>État des sorties de stock</title>
    @include('etats.pdf.styles', ['taille' => 11])
</head>

<body>
    @include('etats.pdf.entete', ['titre' => 'ÉTAT DES SORTIES DE STOCK', 'periode' => FormatEtat::periode($dateDebut, $dateFin)])

    <table>
        <thead>
            <tr>
                <th rowspan="2" style="width: 14%;">DATE</th>
                <th rowspan="2">INTITULÉ</th>
                <th colspan="2">SORTIE DE LA PÉRIODE</th>
            </tr>
            <tr>
                <th style="width: 14%;">QUANTITÉ</th>
                <th style="width: 20%;">VALEUR</th>
            </tr>
        </thead>
        <tbody>
            @if (count($data) == 0)
                <tr class="aucune-donnee">
                    <td colspan="4">AUCUNE DONNÉE DISPONIBLE POUR LA PÉRIODE SÉLECTIONNÉE</td>
                </tr>
            @endif

            @foreach ($etat['groupes'] as $categorie => $groupe)
                <tr class="ligne-categorie">
                    <td colspan="4">CATÉGORIE : {{ Classement::majuscules($categorie) }}</td>
                </tr>
                @foreach (collect($groupe['lignes'])->groupBy('article_id') as $lignes)
                    <tr class="ligne-groupe">
                        <td colspan="4">INTITULÉ : {{ Classement::majuscules($lignes->first()['article']) }}</td>
                    </tr>
                    @foreach ($lignes as $ligne)
                        <tr>
                            <td class="nowrap">{{ FormatEtat::date($ligne['date']) }}</td>
                            <td>{{ $ligne['article'] }}</td>
                            <td>{{ FormatEtat::quantite($ligne['quantite']) }}</td>
                            <td>{{ FormatEtat::montant($ligne['valeur']) }}</td>
                        </tr>
                    @endforeach
                @endforeach
                <tr class="ligne-total">
                    <td colspan="3" class="libelle">TOTAL CATÉGORIE {{ Classement::majuscules($categorie) }}</td>
                    <td>{{ Presentation::total($groupe['totaux']['valeur']) }}</td>
                </tr>
            @endforeach

            @if (count($data))
                <tr class="ligne-total-groupe">
                    <td colspan="3" class="libelle">TOTAL GÉNÉRAL</td>
                    <td>{{ Presentation::total($etat['totaux']['valeur']) }}</td>
                </tr>
            @endif
        </tbody>
    </table>

    @include('etats.pdf.notes', ['lacunes' => $lacunes ?? [], 'totalPartiel' => $etat['totaux']['valeur']['partiel']])
</body>

</html>

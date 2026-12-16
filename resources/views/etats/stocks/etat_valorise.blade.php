@php
    use App\Etats\FormatEtat;
    use App\Etats\Presentation;
    use App\Etats\Classement;
    $cles = ['stock_debut_valeur', 'entree_valeur', 'sortie_valeur', 'ajust_plus_valeur', 'ajust_moins_valeur', 'stock_fin_valeur'];
    $etat = Presentation::parCategorie($data, $cles);
    $partiel = collect($etat['totaux'])->contains(fn ($t) => $t['partiel']);
@endphp
<!DOCTYPE html>
<html>

<head>
    <meta charset="utf-8">
    <title>État valorisé des stocks</title>
    @include('etats.pdf.styles', ['taille' => 8])
</head>

<body>
    @include('etats.pdf.entete', ['titre' => 'ÉTAT VALORISÉ DES STOCKS', 'periode' => FormatEtat::periode($dateDebut, $dateFin)])

    <table>
        <thead>
            <tr>
                <th rowspan="2">INTITULÉ</th>
                <th colspan="2">STOCK EN DÉBUT DE PÉRIODE</th>
                <th colspan="2">ENTRÉE DE LA PÉRIODE</th>
                <th colspan="2">SORTIE DE LA PÉRIODE</th>
                <th colspan="2">AJUSTEMENTS + (SURPLUS)</th>
                <th colspan="2">AJUSTEMENTS − (MANQUES)</th>
                <th colspan="2">STOCK EN FIN DE PÉRIODE</th>
            </tr>
            <tr>
                <th>QTÉ</th>
                <th>VALEUR</th>
                <th>QTÉ</th>
                <th>VALEUR</th>
                <th>QTÉ</th>
                <th>VALEUR</th>
                <th>QTÉ</th>
                <th>VALEUR</th>
                <th>QTÉ</th>
                <th>VALEUR</th>
                <th>QTÉ</th>
                <th>VALEUR</th>
            </tr>
        </thead>
        <tbody>
            @if (count($data) == 0)
                <tr class="aucune-donnee">
                    <td colspan="13">AUCUNE DONNÉE DISPONIBLE POUR LA PÉRIODE SÉLECTIONNÉE</td>
                </tr>
            @endif

            @foreach ($etat['groupes'] as $categorie => $groupe)
                <tr class="ligne-categorie">
                    <td colspan="13">CATÉGORIE : {{ Classement::majuscules($categorie) }}</td>
                </tr>
                @foreach ($groupe['lignes'] as $ligne)
                    <tr>
                        <td>{{ $ligne['article'] }}</td>
                        <td>{{ FormatEtat::quantite($ligne['stock_debut_qte']) }}</td>
                        <td>{{ FormatEtat::montant($ligne['stock_debut_valeur']) }}</td>
                        <td>{{ FormatEtat::quantite($ligne['entree_qte']) }}</td>
                        <td>{{ FormatEtat::montant($ligne['entree_valeur']) }}</td>
                        <td>{{ FormatEtat::quantite($ligne['sortie_qte']) }}</td>
                        <td>{{ FormatEtat::montant($ligne['sortie_valeur']) }}</td>
                        <td>{{ FormatEtat::quantite($ligne['ajust_plus_qte']) }}</td>
                        <td>{{ FormatEtat::montant($ligne['ajust_plus_valeur']) }}</td>
                        <td>{{ FormatEtat::quantite($ligne['ajust_moins_qte']) }}</td>
                        <td>{{ FormatEtat::montant($ligne['ajust_moins_valeur']) }}</td>
                        <td>{{ FormatEtat::quantite($ligne['stock_fin_qte']) }}</td>
                        <td>{{ FormatEtat::montant($ligne['stock_fin_valeur']) }}</td>
                    </tr>
                @endforeach
                <tr class="ligne-total">
                    {{-- Libellé étendu sur la colonne de quantité vide qui le suit (lisibilité). --}}
                    <td class="libelle" colspan="2">TOTAL CATÉGORIE {{ Classement::majuscules($categorie) }}</td>
                    @foreach ($cles as $cle)
                        @if (! $loop->first)
                            <td></td>
                        @endif
                        <td class="nowrap">{{ Presentation::total($groupe['totaux'][$cle]) }}</td>
                    @endforeach
                </tr>
            @endforeach

            @if (count($data))
                <tr class="ligne-total-groupe">
                    {{-- Libellé étendu sur la colonne de quantité vide qui le suit (lisibilité). --}}
                    <td class="libelle" colspan="2">TOTAL GÉNÉRAL</td>
                    @foreach ($cles as $cle)
                        @if (! $loop->first)
                            <td></td>
                        @endif
                        <td class="nowrap">{{ Presentation::total($etat['totaux'][$cle]) }}</td>
                    @endforeach
                </tr>
            @endif
        </tbody>
    </table>

    @include('etats.pdf.notes', ['lacunes' => $lacunes ?? [], 'totalPartiel' => $partiel])
</body>

</html>

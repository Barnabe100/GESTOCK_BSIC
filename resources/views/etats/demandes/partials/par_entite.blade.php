{{--
    Corps commun des états « demandes par agence » et « par département »
    ($etat : App\Etats\EtatsDemandes::etat). Entités puis catégories triées
    alphabétiquement, articles triés dans chaque catégorie ; VALEUR = quantité
    livrée × CMUP applicable à la livraison.
--}}
@php
    use App\Etats\FormatEtat;
    use App\Etats\Presentation;
    use App\Etats\Classement;
@endphp
<table>
    <tbody>
        @if (count($etat['groupes']))
            @foreach ($etat['groupes'] as $groupe)
                <tr class="ligne-groupe">
                    <td colspan="8">{{ $etat['libelle'] }} : {{ Classement::majuscules($groupe['nom']) }}</td>
                </tr>
                @foreach ($groupe['categories'] as $categorie => $bloc)
                    <tr class="ligne-categorie">
                        <td colspan="8">CATÉGORIE : {{ Classement::majuscules($categorie) }}</td>
                    </tr>
                    <tr>
                        <th>DATE</th>
                        <th>N° DEMANDE</th>
                        <th>ARTICLE</th>
                        <th>UTILISATEUR</th>
                        <th>NB DEMANDÉ</th>
                        <th>NB ACCORDÉ</th>
                        <th>CMUP</th>
                        <th>VALEUR</th>
                    </tr>
                    @foreach ($bloc['lignes'] as $ligne)
                        <tr>
                            <td class="nowrap">{{ FormatEtat::date($ligne['date']) }}</td>
                            <td class="nowrap">{{ $ligne['numero'] }}</td>
                            <td>{{ $ligne['article'] }}</td>
                            <td>{{ $ligne['utilisateur'] }}</td>
                            <td>{{ FormatEtat::quantite($ligne['demande']) }}</td>
                            <td>{{ FormatEtat::quantite($ligne['accorde']) }}</td>
                            <td class="nowrap">{{ FormatEtat::cmup($ligne['cmp']) }}</td>
                            <td class="nowrap">{{ FormatEtat::montant($ligne['valeur']) }}</td>
                        </tr>
                    @endforeach
                    <tr class="ligne-total">
                        <td colspan="7" class="libelle">TOTAL CATÉGORIE {{ Classement::majuscules($categorie) }}</td>
                        <td class="nowrap">{{ Presentation::total($bloc['totaux']['valeur']) }}</td>
                    </tr>
                @endforeach
                <tr class="ligne-total-groupe">
                    <td colspan="7" class="libelle">{{ $etat['libelleTotal'] }} {{ Classement::majuscules($groupe['nom']) }}</td>
                    <td class="nowrap">{{ Presentation::total($groupe['totaux']['valeur']) }}</td>
                </tr>
            @endforeach
            <tr class="ligne-total-groupe">
                <td colspan="7" class="libelle">TOTAL GÉNÉRAL</td>
                <td class="nowrap">{{ Presentation::total($etat['totaux']['valeur']) }}</td>
            </tr>
        @else
            <tr class="aucune-donnee">
                <td colspan="8">AUCUNE DONNÉE DISPONIBLE POUR LA PÉRIODE SÉLECTIONNÉE</td>
            </tr>
        @endif
    </tbody>
</table>

@include('etats.pdf.notes', ['lacunes' => $etat['lacunes'], 'totalPartiel' => $etat['totaux']['valeur']['partiel']])

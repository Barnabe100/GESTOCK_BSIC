{{--
    En-tête commun des états PDF : logo BSIC à gauche (taille et position
    d'origine : 100 px, centré dans une colonne de 20 %), titre centré sur la
    page (colonne de droite symétrique), période en dessous. Le titre tient
    sur une ligne, deux au maximum, sans chevaucher le logo.
--}}
<table class="etat-entete">
    <tr>
        <td style="width: 20%; text-align: center;">
            <img src="{{ public_path('assets/BSICBF-1.png') }}" width="100" alt="BSIC">
        </td>
        <td style="width: 60%;">
            <div class="etat-titre">{{ $titre }}</div>
            @isset($periode)
                <div class="etat-periode">{{ $periode }}</div>
            @endisset
        </td>
        <td style="width: 20%;"></td>
    </tr>
</table>

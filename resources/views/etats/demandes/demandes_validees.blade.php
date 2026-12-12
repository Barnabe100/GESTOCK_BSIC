@php
    use App\Etats\FormatEtat;
@endphp
<!DOCTYPE html>
<html>

<head>
    <meta charset="utf-8">
    <title>Demandes validées</title>
    @include('etats.pdf.styles', ['taille' => 12, 'fondEntete' => '#eeeeee'])
    <style>
        th,
        td {
            padding: 8px;
        }

        td {
            text-align: left;
        }
    </style>
</head>

<body>
    @include('etats.pdf.entete', ['titre' => 'ÉTAT DES DEMANDES VALIDÉES'])

    <table>
        <thead>
            <tr>
                {{-- Correctif final D5 : référence métier de la demande. --}}
                <th>N° demande</th>
                <th>Objet</th>
                <th>Date</th>
                <th>Utilisateur</th>
                <th>Validation</th>
            </tr>
        </thead>
        <tbody>
            @foreach ($demandes as $demande)
                <tr>
                    <td class="nowrap">{{ $demande->numero }}</td>
                    <td>{{ $demande->objet }}</td>
                    <td class="nowrap">{{ FormatEtat::date($demande->date) }}</td>
                    <td>{{ $demande->user->prenom ?? '' }} {{ $demande->user->name ?? '' }}</td>
                    <td>
                        Validée
                    </td>
                </tr>
            @endforeach
        </tbody>
    </table>
</body>

</html>

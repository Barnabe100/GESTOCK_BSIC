@php
    use App\Etats\EtatsArticles;
@endphp
<!DOCTYPE html>
<html>

<head>
    <meta charset="utf-8">
    <title>Stock par article</title>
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
    @include('etats.pdf.entete', ['titre' => 'ÉTAT DU STOCK PAR ARTICLE'])

    <table>
        <thead>
            <tr>
                <th>Code</th>
                <th>Désignation</th>
                <th>Catégorie</th>
                <th>Stock disponible</th>
                <th>Stock sécurité</th>
                <th>État stock</th>
            </tr>
        </thead>
        <tbody>
            @foreach ($articles as $article)
                <tr>
                    <td>{{ $article->code }}</td>
                    {{-- La désignation d'un article est son libellé (aucune colonne « designation »). --}}
                    <td>{{ $article->libelle }}</td>
                    <td>{{ $article->categorie->libelle ?? '' }}</td>
                    <td>{{ $article->stock_disponible }}</td>
                    <td>{{ $article->stock_securite }}</td>
                    <td>{{ EtatsArticles::etatStock($article) }}</td>
                </tr>
            @endforeach
        </tbody>
    </table>
</body>

</html>

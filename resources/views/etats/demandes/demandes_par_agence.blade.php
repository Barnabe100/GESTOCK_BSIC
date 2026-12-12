<!DOCTYPE html>
<html>

<head>
    <meta charset="utf-8">
    <title>État des demandes par agence</title>
    @include('etats.pdf.styles', ['taille' => 10])
</head>

<body>
    @include('etats.pdf.entete', ['titre' => 'ÉTAT DES DEMANDES PAR AGENCE', 'periode' => \App\Etats\FormatEtat::periode($dateDebut, $dateFin)])

    @include('etats.demandes.partials.par_entite', ['etat' => $etat])
</body>

</html>

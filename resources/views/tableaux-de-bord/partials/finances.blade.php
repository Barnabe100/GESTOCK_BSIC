{{-- C-Q1 et Q5 : zone financière distincte (SuperAdmin, Gestionnaire, ValidateurCommande). --}}
@if ($finances)
    <div class="card shadow-sm mb-4" id="zone-financiere">
        <div class="card-header bg-dark text-white">Zone financière : commandes validées en {{ $finances['annee'] }}</div>
        <div class="card-body d-flex flex-wrap gap-4 align-items-center">
            <span>Montant total validé : <strong>{{ number_format($finances['total'], 0, ',', ' ') }} FCFA</strong></span>
            <span>dont déjà livré : <strong>{{ number_format($finances['livre'], 0, ',', ' ') }} FCFA</strong></span>
            <small class="text-muted">Commandes validées non archivées ; année civile {{ $finances['annee'] }} selon la date de validation.</small>
        </div>
    </div>
@endif

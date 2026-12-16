{{-- Retrait d'un article non compté (inventaire partiel, avant soumission). --}}
@if (! $ligne->estComptee())
    <form method="POST" action="{{ route('inventaires.lignes.retirer', [$inventaire, $ligne->id]) }}" onsubmit="return confirm('Retirer « {{ addslashes($ligne->article_libelle) }} » de l’inventaire ?');">
        @csrf
        @method('DELETE')
        <button class="btn btn-outline-danger btn-sm" title="Retirer de l’inventaire"><i class="fas fa-times"></i></button>
    </form>
@endif

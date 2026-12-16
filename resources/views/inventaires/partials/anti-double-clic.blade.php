{{-- Anti double clic sur les formulaires sensibles (le serveur reste idempotent). --}}
@once
    @push('scripts')
        <script>
            // La pile « scripts » est rendue deux fois par le gabarit : exécution unique, après le chargement du DOM.
            if (!window.gestokInventaire_antiDoubleClic) {
                window.gestokInventaire_antiDoubleClic = true;
                document.addEventListener('DOMContentLoaded', function () {

            // Anti double clic : un formulaire sensible n'est envoyé qu'une fois
            // (le serveur reste idempotent de toute façon).
            document.addEventListener('submit', function (e) {
                if (e.target.classList && e.target.classList.contains('form-une-fois')) {
                    if (e.target.dataset.envoye) { e.preventDefault(); return; }
                    e.target.dataset.envoye = '1';
                    e.target.querySelectorAll('button[type=submit], button:not([type])').forEach(b => b.disabled = true);
                }
            });

                });
            }
        </script>
    @endpush
@endonce

# PDF.js dans GESTOK

Bibliothèque de rendu PDF utilisée par la visionneuse intégrée
(`resources/views/partials/visionneuse-pdf.blade.php`).

| Élément | Valeur |
|---|---|
| Projet | PDF.js (Mozilla), https://mozilla.github.io/pdf.js/ |
| Paquet | `pdfjs-dist` **4.10.38**, build « legacy » (compatibilité navigateurs élargie) |
| Licence | Apache-2.0 (`LICENSE`) ; polices standard : licences Foxit et Liberation (`standard_fonts/LICENSE_*`) |
| Intégrité de l'archive npm | SHA-256 `1011b38553532d7078c59f26b15a471f8dae00f101b60e2add9b8511737a1ce0` |

## Fichiers

| Fichier | Origine dans le paquet | Empreinte SHA-256 |
|---|---|---|
| `pdf.min.js` | `legacy/build/pdf.min.mjs` | `44ec6f011027ee77791386b66c14876a5fc29e20bf0433c07c6726fff7212b72` |
| `pdf.worker.min.js` | `legacy/build/pdf.worker.min.mjs` | `bd88805178a26c729db8c0107a5b630cb900ec070f4d8c7529a3e45530afd41d` |
| `standard_fonts/` | `standard_fonts/` | — |

## Notes

- **Renommage `.mjs` → `.js`.** Ce sont des modules ECMAScript, chargés par `import()`. Le navigateur exige pour eux un type MIME JavaScript ; certains serveurs (Apache, Nginx, IIS) ne déclarent pas `.mjs` par défaut. L'extension `.js` évite cette configuration. Le contenu n'est pas modifié.
- **Faille CVE-2024-4367** (exécution de code par une police piégée) : corrigée à partir de la version 4.2.67. La visionneuse fixe en plus `isEvalSupported: false`.
- **Mise à jour :** remplacer les fichiers par ceux d'une nouvelle version de `pdfjs-dist` (build `legacy`), puis mettre à jour ce document et l'empreinte. Un seul exemplaire de PDF.js doit exister dans le projet.

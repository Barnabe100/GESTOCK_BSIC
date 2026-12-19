<?php

namespace App\Http\Controllers;

use App\Articles\CodificationArticle;
use App\Models\TypeArticle;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use Illuminate\Http\Request;
use App\Exports\TypeArticlesExport;
use Maatwebsite\Excel\Facades\Excel;


class TypeArticleController extends Controller
{
    public function index()
    {
        $typeArticles = TypeArticle::where('archiver', 0)
            ->latest()
            ->get();

        return view('type_articles.index', compact('typeArticles'))
            ->with('success', 'Type d\'article créé avec succès 👍');
    }

    public function create()
    {
        return view('type_articles.create');
    }

    public function store(Request $request)
    {
        $request->validate([
            'libelle' => 'required',
            'description' => 'nullable',
        ]);

        // Complément E5 : code de type contrôlé côté serveur (majuscules,
        // chiffres, tirets intérieurs ; ni espace ni underscore ; unique).
        [$code, $erreur] = CodificationArticle::validerCodeType($request->input('code'));
        if ($erreur) {
            throw ValidationException::withMessages(['code' => $erreur]);
        }

        TypeArticle::create([
            'code' => $code,
            'libelle' => $request->libelle,
            'description' => $request->description,
        ]);

        return redirect()->route('type-articles.index')
            ->with('success', 'Type d\'article créé avec succès');
    }

    public function show($id)
    {
        $typeArticle = TypeArticle::findOrFail($id);

        return view('type_articles.show', compact('typeArticle'));
    }

    public function edit($id)
    {
        $typeArticle = TypeArticle::findOrFail($id);
        // Complément E5 : informations de conformité et de verrouillage du code.
        $codeConforme = CodificationArticle::codeTypeConforme($typeArticle->code);
        $articlesCodifies = CodificationArticle::articlesCodifies($typeArticle);

        return view('type_articles.edit', compact('typeArticle', 'codeConforme', 'articlesCodifies'));
    }

    public function update(Request $request, $id)
    {
        $request->validate([
            'libelle' => 'required',
            'description' => 'nullable',
        ]);

        $typeArticle = TypeArticle::findOrFail($id);

        // Complément E5 : le code n'est jamais transformé automatiquement.
        // - Code inchangé (même ancien et non conforme) : conservé tel quel.
        // - Nouveau code : contrôlé (format, unicité). Le code d'un type dont
        //   des articles portent déjà le préfixe ne change plus (sinon ces codes
        //   deviendraient incohérents), sauf régularisation d'un code non
        //   conforme, explicite et journalisée.
        $code = $typeArticle->code;
        $saisi = trim((string) $request->input('code', $typeArticle->code));
        $avertissement = null;

        if ($saisi !== (string) $typeArticle->code) {
            $ancienConforme = CodificationArticle::codeTypeConforme($typeArticle->code);
            $codifies = CodificationArticle::articlesCodifies($typeArticle);

            if ($ancienConforme && $codifies > 0) {
                throw ValidationException::withMessages(['code' => sprintf(
                    'Le code « %s » ne peut plus être modifié : %d article(s) sont codifiés avec le préfixe « %s ».',
                    $typeArticle->code, $codifies, CodificationArticle::prefixe($typeArticle)
                )]);
            }

            [$code, $erreur] = CodificationArticle::validerCodeType($saisi, $typeArticle->id);
            if ($erreur) {
                throw ValidationException::withMessages(['code' => $erreur]);
            }

            if (! $ancienConforme) {
                // Régularisation explicite d'un ancien code non conforme : tracée.
                Log::notice('GESTOK : régularisation du code d’un type d’article', [
                    'type_article_id' => $typeArticle->id,
                    'ancien_code' => $typeArticle->code,
                    'nouveau_code' => $code,
                    'raison' => CodificationArticle::raisonNonConformiteType($typeArticle->code),
                    'articles_portant_l_ancien_prefixe' => $codifies,
                    'par' => auth()->id(),
                ]);
                if ($codifies > 0) {
                    $avertissement = sprintf('%d article(s) gardent leur code actuel (préfixe « %s ») : à mettre en conformité explicitement depuis leur fiche.',
                        $codifies, CodificationArticle::prefixe($typeArticle));
                }
            }
        }

        // L1 (M-05, A-28) : modification journalisée (valeurs avant / après).

        $avantModification = $typeArticle->only(['code', 'libelle', 'description']);

        $typeArticle->update([
            'code' => $code,
            'libelle' => $request->libelle,
            'description' => $request->description,
        ]);

        app(\App\Parametrage\JournalReferentiels::class)->consignerModification($typeArticle, 'type_article', $avantModification, ['code', 'libelle', 'description']);

        return redirect()->route('type-articles.index')
            ->with('success', 'Type d\'article modifié avec succès')
            ->with('warning', $avertissement);
    }

    public function destroy(\Illuminate\Http\Request $request, $id)
    {
        $typeArticle = TypeArticle::findOrFail($id);

        // M-04 : refus si des articles actifs y sont rattachés ; journalisé.
        try {
            app(\App\Parametrage\ArchivageReferentiels::class)->archiverTypeArticle($typeArticle, $request->input('motif_archivage'), auth()->user());
        } catch (\App\Parametrage\RefusArchivage $e) {
            return back()->with('error', $e->getMessage());
        }

        return redirect()->route('type-articles.index')
            ->with('success', 'Type d\'article archivé avec succès');
    }

    // Export Excel
    public function exportExcel()
    {
        return Excel::download(
            new TypeArticlesExport,
            'types_articles.xlsx'
        );
    }

    // Export CSV
    public function exportCsv()
    {
        return Excel::download(
            new TypeArticlesExport,
            'types_articles.csv'
        );
    }
}

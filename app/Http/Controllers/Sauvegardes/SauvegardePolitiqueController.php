<?php

namespace App\Http\Controllers\Sauvegardes;

use App\Http\Controllers\Controller;
use App\Models\SauvegardeParametres;
use App\Models\SauvegardePolitique;
use App\Sauvegardes\JournalSauvegardes;
use App\Sauvegardes\PlanificationSauvegardes;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/** Politiques de sauvegarde automatique et réglages généraux (rétention, seuils). */
class SauvegardePolitiqueController extends Controller
{
    public function __construct(private readonly JournalSauvegardes $journal)
    {
    }

    public function index()
    {
        return view('sauvegardes.politiques.index', [
            'politiques' => SauvegardePolitique::withCount('sauvegardes')->orderBy('nom')->get(),
            'parametres' => SauvegardeParametres::courants(),
        ]);
    }

    public function create()
    {
        return view('sauvegardes.politiques.form', ['politique' => new SauvegardePolitique([
            'active' => true, 'frequence' => SauvegardePolitique::QUOTIDIENNE, 'heure' => '02:00',
            'conserver_quotidiennes' => 7, 'conserver_hebdomadaires' => 4, 'conserver_mensuelles' => 12,
        ])]);
    }

    public function store(Request $request)
    {
        $donnees = $this->valider($request);
        $p = DB::transaction(function () use ($donnees, $request) {
            $p = SauvegardePolitique::create($donnees + ['modifie_par' => $request->user()->id]);
            $p->forceFill(['prochaine_execution_le' => $p->active ? PlanificationSauvegardes::prochaine($p, now()) : null])->save();
            $this->journal->consigner('politique', $p->id, $p->nom, 'politique_creee', $this->resume($p), $request->user());

            return $p;
        });

        return redirect()->route('sauvegardes.politiques.index')->with('success', "Politique « {$p->nom} » créée.");
    }

    public function edit(SauvegardePolitique $politique)
    {
        return view('sauvegardes.politiques.form', compact('politique'));
    }

    public function update(Request $request, SauvegardePolitique $politique)
    {
        $donnees = $this->valider($request, $politique->id);
        DB::transaction(function () use ($politique, $donnees, $request) {
            $avant = $this->resume($politique);
            $politique->fill($donnees + ['modifie_par' => $request->user()->id])->save();
            $politique->forceFill(['prochaine_execution_le' => $politique->active ? PlanificationSauvegardes::prochaine($politique, now()) : null])->save();
            $apres = $this->resume($politique);
            $this->journal->consigner('politique', $politique->id, $politique->nom, 'politique_modifiee', [
                'avant' => array_diff_assoc($avant, $apres), 'après' => array_diff_assoc($apres, $avant),
            ], $request->user());
        });

        return redirect()->route('sauvegardes.politiques.index')->with('success', "Politique « {$politique->nom} » enregistrée.");
    }

    public function parametres(Request $request)
    {
        $donnees = $request->validate([
            'minimum_verifiees' => ['required', 'integer', 'between:1,100'],
            'conservation_manuelles_jours' => ['required', 'integer', 'between:1,3650'],
            'seuil_alerte_pourcent' => ['required', 'integer', 'between:1,90'],
            'seuil_alerte_mo' => ['required', 'integer', 'between:100,10000000'],
        ], [
            'minimum_verifiees.between' => 'Le nombre minimal de sauvegardes vérifiées doit être compris entre 1 et 100.',
            'conservation_manuelles_jours.between' => 'La durée de conservation doit être comprise entre 1 et 3 650 jours.',
            'seuil_alerte_pourcent.between' => 'Le seuil en pourcentage doit être compris entre 1 et 90.',
            'seuil_alerte_mo.between' => 'Le seuil en Mo doit être compris entre 100 et 10 000 000.',
        ]);
        $p = SauvegardeParametres::courants();
        $avant = $p->only(array_keys($donnees));
        $p->forceFill($donnees + ['modifie_par' => $request->user()->id])->save();
        $this->journal->consigner('parametres', $p->id, 'Réglages', 'parametres_modifies', [
            'avant' => array_diff_assoc(array_map('strval', $avant), array_map('strval', $donnees)),
            'après' => array_diff_assoc(array_map('strval', $donnees), array_map('strval', $avant)),
        ], $request->user());

        return redirect()->route('sauvegardes.politiques.index')->with('success', 'Réglages de rétention et d’alerte enregistrés.');
    }

    private function valider(Request $request, ?int $ignorer = null): array
    {
        $donnees = $request->validate(PlanificationSauvegardes::regles($ignorer), PlanificationSauvegardes::MESSAGES);
        $donnees['active'] = $request->boolean('active');
        $donnees['jours'] = $donnees['frequence'] === SauvegardePolitique::HEBDOMADAIRE ? array_values(array_unique(array_map('intval', $donnees['jours'] ?? []))) : null;
        $donnees['jour_du_mois'] = $donnees['frequence'] === SauvegardePolitique::MENSUELLE ? (int) $donnees['jour_du_mois'] : null;
        $donnees['duree_max_jours'] = $donnees['duree_max_jours'] ?? null;

        return $donnees;
    }

    /** @return array<string, string> */
    private function resume(SauvegardePolitique $p): array
    {
        return [
            'active' => $p->active ? 'oui' : 'non',
            'fréquence' => $p->resumeFrequence(),
            'conservation' => "{$p->conserver_quotidiennes} j / {$p->conserver_hebdomadaires} sem. / {$p->conserver_mensuelles} mois".($p->duree_max_jours ? " / max {$p->duree_max_jours} j" : ''),
        ];
    }
}

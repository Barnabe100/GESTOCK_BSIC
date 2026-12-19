<?php

namespace App\Http\Controllers;

use App\Audit\JournalAudit;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;

/** Lot L1 (A-29) : vue d'audit unifiée, en lecture seule, cloisonnée par rôle. */
class JournalAuditController extends Controller
{
    public function index(Request $request, JournalAudit $journal)
    {
        $autorises = JournalAudit::domainesAutorises($request->user());
        abort_if($autorises === [], 403);

        $filtres = $request->validate([
            'domaine' => ['nullable', 'in:'.implode(',', $autorises)],
            'du' => ['nullable', 'date'],
            'au' => ['nullable', 'date', 'after_or_equal:du'],
        ]);
        $du = isset($filtres['du']) ? Carbon::parse($filtres['du']) : now()->subDays(30);
        $au = isset($filtres['au']) ? Carbon::parse($filtres['au']) : now();

        $evenements = $journal->evenements($request->user(), $filtres['domaine'] ?? null, $du, $au, max(1, (int) $request->query('page', 1)))
            ->withQueryString();

        return view('journal-audit.index', [
            'evenements' => $evenements,
            'domaines' => array_intersect_key(JournalAudit::DOMAINES, array_flip($autorises)),
            'filtres' => ['domaine' => $filtres['domaine'] ?? null, 'du' => $du->toDateString(), 'au' => $au->toDateString()],
        ]);
    }
}

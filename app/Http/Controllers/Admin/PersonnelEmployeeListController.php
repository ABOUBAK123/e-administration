<?php

namespace App\Http\Controllers\Admin;

use App\Exports\PersonnelExtractExport;
use App\Http\Controllers\Controller;
use App\Services\PersonnelExtractService;
use Illuminate\Http\Request;
use Maatwebsite\Excel\Facades\Excel;

/**
 * Gestion des employés > Liste des agents : export Excel, CSV ou PDF des résultats filtrés
 * (direction, emploi, grade, catégorie, recherche).
 */
class PersonnelEmployeeListController extends Controller
{
    public function export(Request $request)
    {
        abort_unless(\App\Services\Personnel\PersonnelSubAccess::allows($request->user(), \App\Services\Personnel\PersonnelSubAccess::EMPLOYEES_LIST, true), 403);
        $admin = app(AdminController::class);
        $m = new \ReflectionMethod($admin, 'resolveAdminScope');
        $m->setAccessible(true);
        $scope = $m->invoke($admin);

        $service = new PersonnelExtractService($scope);
        $filters = PersonnelExtractService::filtersFromRequest($request->query());
        $rows = $service->rows($filters);
        $data = $service->listExportRows($rows);
        $headings = PersonnelExtractService::LIST_HEADINGS;
        $name = 'liste-agents-' . now()->format('Ymd-His');

        return match ($request->query('format')) {
            'csv' => response()->streamDownload(function () use ($data, $headings) {
                $out = fopen('php://output', 'w');
                fwrite($out, "\xEF\xBB\xBF"); // BOM : accents corrects dans Excel
                fputcsv($out, $headings, ';');
                foreach ($data as $line) {
                    fputcsv($out, $line, ';');
                }
                fclose($out);
            }, $name . '.csv', ['Content-Type' => 'text/csv; charset=UTF-8']),
            'pdf' => \Barryvdh\DomPDF\Facade\Pdf::loadView('admin.exports.personnel-list-pdf', [
                'headings' => $headings,
                'rows' => $data,
                'criteria' => $this->criteria($filters),
                'generatedAt' => now()->format('d/m/Y H:i'),
                'userName' => (string) ($request->user()?->name ?? ''),
            ])->setPaper('a4', 'landscape')->download($name . '.pdf'),
            default => Excel::download(new PersonnelExtractExport($data, $headings), $name . '.xlsx'),
        };
    }

    /** Critères actifs, pour l'en-tête du PDF. */
    private function criteria(array $f): array
    {
        $out = [];
        foreach (['direction' => 'Direction', 'job' => 'Emploi', 'grade' => 'Grade', 'category' => 'Catégorie', 'q' => 'Recherche'] as $k => $label) {
            if (!empty($f[$k])) {
                $out[$label] = (string) $f[$k];
            }
        }
        $out['Statut'] = ($f['status'] ?? 'active') === 'all' ? 'Tous les agents' : 'Agents en activité';

        return $out;
    }
}

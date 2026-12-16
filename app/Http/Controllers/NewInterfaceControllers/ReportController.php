<?php

namespace App\Http\Controllers\NewInterfaceControllers;

use App\Domain\Reporting\Repositories\NewTermReportRepository;
use App\Domain\Reporting\Services\ReportFiles;
use App\Domain\Reporting\Services\ReportGeneratorService;
use App\Http\Controllers\Controller;
use App\Models\Enrollment;
use App\Models\Offering;
use App\Models\School;
use App\Models\Term;
use Illuminate\Http\Request;

/**
 * Term cards and report books, on screen and as downloads. The PDFs are built
 * by ReportFiles, which kubo:reports uses too.
 */
class ReportController extends Controller
{
    public function __construct(private ReportFiles $files) {}

    public function overview()
    {
        return view('pages.termreport.index');
    }

    private function resolveSchool(): School
    {
        return School::first();
    }

    public function showTermReport($enrollmentId, $termId)
    {
        $enrollment = Enrollment::findOrFail($enrollmentId);
        $term = Term::findOrFail($termId);

        $termReport = new NewTermReportRepository($enrollment, $term, $this->resolveSchool());
        $reportService = new ReportGeneratorService();
        $reports = $reportService->generateStudentReportPdf($termReport);

        return view('pages.termreport.show', [
            'report' => $reports[0],
            'enrollmentId' => $enrollmentId,
            'termId' => $termId,
            'reportType' => $this->resolveSchool()?->config(\App\Models\SchoolConfig::REPORT_TYPE, 'term') ?? 'term',
        ]);
    }

    public function generateTermReport($enrollmentId, $termId)
    {
        [$pdf, $name] = $this->files->pupilTermCard(Enrollment::findOrFail($enrollmentId), Term::findOrFail($termId));

        return $pdf->download($name);
    }

    /**
     * The "Report Book": a term-collapsed annual grid for one pupil (terms down,
     * subjects across) mirroring the reusable paper booklet some schools keep.
     * ?empty=1 prints a blank template (structure only) for filling by hand.
     */
    public function reportBook(Request $request, $enrollmentId)
    {
        [$pdf, $name] = $this->files->pupilReportBook($enrollmentId, $request->boolean('empty'));

        return $pdf->download($name);
    }

    /** The report book shown on screen (same layout as the PDF) with a Download-PDF button. */
    public function reportBookScreen(Request $request, $enrollmentId)
    {
        [, $data] = $this->files->reportBookPayload($enrollmentId, $request->boolean('empty'));

        // The PDF passes the logo as a filesystem path (for DomPDF); the browser needs a URL.
        $logoPath = $data['school']->logo_path ?? null;
        $data['logo'] = ($logoPath && file_exists(public_path($logoPath))) ? asset($logoPath) : null;

        return view('pages.report.report-book', $data + ['enrollmentId' => (int) $enrollmentId]);
    }

    /** Report books for a whole class in one PDF (one pupil per page). */
    public function classReportBook(Request $request, Offering $offering)
    {
        [$pdf, $name] = $this->files->classReportBooks($offering, $request->boolean('empty'));

        return $pdf->download($name);
    }

    /** Every card of one class for a term. */
    public function generateClassTermReport(Offering $offering, $termId)
    {
        $term = Term::findOrFail($termId);
        abort_unless((int) $term->schoolyear_id === (int) $offering->schoolyear_id, 404);

        [$pdf, $name] = $this->files->classTermCards($offering, $term);

        return $pdf->download($name);
    }
}

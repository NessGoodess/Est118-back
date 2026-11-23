<?php

namespace App\Http\Controllers;

use App\Models\Guardian;
use App\Models\Profile;
use App\Services\People\GuardianLinkageReportService;
use Barryvdh\DomPDF\Facade\Pdf;
use Symfony\Component\HttpFoundation\Response;

class GuardianLinkageReportController extends Controller
{
    public function __construct(
        private readonly GuardianLinkageReportService $report,
    ) {}

    public function pdf(Guardian $guardian): Response
    {
        return $this->download($this->report->payloadForGuardian($guardian));
    }

    public function pdfForProfile(Profile $profile): Response
    {
        $profile->loadMissing(['guardian', 'teacher.schoolClasses.subject', 'staff', 'student']);

        if ($profile->student && ! $profile->guardian && ! $profile->staff && ! $profile->teacher) {
            abort(422, 'El perfil pertenece a un alumno y no tiene vínculos de personal o tutor.');
        }

        return $this->download($this->report->payloadForProfile($profile));
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function download(array $payload): Response
    {
        $this->ensureFontsDirectory();

        $students = collect($payload['students'] ?? []);

        $pdf = Pdf::loadView('pdf.guardian-linkage', [
            'school' => config('app.school_name', config('app.name')),
            'tutor' => $payload,
            'primary' => $students->where('role', 'primary')->values()->all(),
            'secondary' => $students->where('role', 'secondary')->values()->all(),
            'linked' => $students->where('role', 'linked')->values()->all(),
            'generatedAt' => now()->timezone(config('app.timezone'))->format('d/m/Y H:i'),
        ])->setPaper('letter');

        $safeName = preg_replace('/[^A-Za-z0-9_-]+/', '_', (string) ($payload['name'] ?? 'tutor')) ?: 'tutor';

        return $pdf->download("reporte-tutor-{$safeName}.pdf");
    }

    private function ensureFontsDirectory(): void
    {
        $fontsDir = storage_path('fonts');
        if (! is_dir($fontsDir)) {
            mkdir($fontsDir, 0755, true);
        }
    }
}

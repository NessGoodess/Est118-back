<?php

namespace App\Http\Controllers\Schedules;

use App\Exceptions\ScheduleImportBlockedException;
use App\Http\Controllers\Controller;
use App\Http\Requests\Schedules\ImportSchedulesRequest;
use App\Services\Schedules\ScheduleImportService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\UploadedFile;
use RuntimeException;
use Throwable;

class ScheduleImportController extends Controller
{
    public function __construct(
        private readonly ScheduleImportService $importer,
    ) {}

    public function store(ImportSchedulesRequest $request): JsonResponse
    {
        @ini_set('memory_limit', '512M');
        @set_time_limit(180);

        $grupos = $request->file('grupos');
        $docentes = $request->file('docentes');
        if (! $grupos instanceof UploadedFile) {
            return response()->json([
                'success' => false,
                'message' => 'Sube el Excel de horarios por grupo.',
            ], 422);
        }

        $gruposPath = $grupos->getRealPath() ?: $grupos->getPathname();
        $docentesPath = $docentes instanceof UploadedFile
            ? ($docentes->getRealPath() ?: $docentes->getPathname())
            : null;

        try {
            $summary = $this->importer->import(
                academicYearId: (int) $request->validated('academic_year_id'),
                gruposPath: (string) $gruposPath,
                docentesPath: $docentesPath,
                dryRun: $request->boolean('dry_run', true),
                importedBy: $request->user(),
                subjectMap: $request->subjectMap(),
                teacherMap: $request->teacherMap(),
                confirmOverwrite: $request->boolean('confirm_overwrite'),
            );
        } catch (ScheduleImportBlockedException $e) {
            return response()->json([
                'success' => false,
                'message' => $e->getMessage(),
                'data' => $e->summary->toArray(),
            ], 422);
        } catch (RuntimeException $e) {
            return response()->json([
                'success' => false,
                'message' => $e->getMessage(),
            ], 422);
        } catch (Throwable $e) {
            report($e);

            return response()->json([
                'success' => false,
                'message' => 'No se pudo leer el Excel de horarios.',
            ], 500);
        }

        $dryRun = $summary->dryRun;

        return response()->json([
            'success' => true,
            'message' => $dryRun ? 'Simulación lista. Revisa el resumen antes de aplicar.' : 'Horarios aplicados.',
            'data' => $summary->toArray(),
        ]);
    }
}

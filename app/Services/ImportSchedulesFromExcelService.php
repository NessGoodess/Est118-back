<?php

namespace App\Services;

use App\Models\User;
use App\Services\Schedules\ScheduleImportService;

/**
 * @deprecated Use App\Services\Schedules\ScheduleImportService
 */
class ImportSchedulesFromExcelService
{
    public function __construct(
        private readonly ScheduleImportService $importer,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function import(
        int $academicYearId,
        string $gruposPath,
        ?string $docentesPath = null,
        bool $dryRun = true,
        ?User $importedBy = null,
    ): array {
        return $this->importer->import(
            academicYearId: $academicYearId,
            gruposPath: $gruposPath,
            docentesPath: $docentesPath,
            dryRun: $dryRun,
            importedBy: $importedBy,
        )->toArray();
    }
}

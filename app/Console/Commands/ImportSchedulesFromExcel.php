<?php

namespace App\Console\Commands;

use App\Models\AcademicYear;
use App\Services\Schedules\ScheduleImportService;
use Illuminate\Console\Command;

class ImportSchedulesFromExcel extends Command
{
    protected $signature = 'schedules:import-excel
                            {--year= : ID del ciclo escolar}
                            {--grupos= : Ruta al Excel HORARIOS GRUPOS}
                            {--docentes= : Ruta al Excel HORARIOS DOCENTES}
                            {--write : Persiste. Sin este flag es simulación}
                            {--dry-run : Legacy: simula (es el default)}';

    protected $description = 'Importa horarios de grupo y taller desde los Excel institucionales. No asigna taller al alumno.';

    public function __construct(
        private readonly ScheduleImportService $importer
    ) {
        parent::__construct();
    }

    public function handle(): int
    {
        @ini_set('memory_limit', '512M');

        $yearId = (int) $this->option('year');
        if ($yearId <= 0) {
            $yearId = (int) AcademicYear::query()->where('is_active', true)->value('id');
        }
        if ($yearId <= 0) {
            $this->error('Indica --year o activa un ciclo escolar.');

            return self::FAILURE;
        }

        $root = dirname(base_path());
        $listas = $root.DIRECTORY_SEPARATOR.'listasExcel';
        $gruposDefault = $this->firstExisting([
            $listas.DIRECTORY_SEPARATOR.'HORARIOS GRUPOS 26 - 27 real.xlsx',
            $root.DIRECTORY_SEPARATOR.'HORARIOS GRUPOS 25 - 26.xlsx',
        ]);
        $docentesDefault = $this->firstExisting([
            $listas.DIRECTORY_SEPARATOR.'HORARIOS DOCENTES 26 - 27 REAL.xlsx',
            $root.DIRECTORY_SEPARATOR.'HORARIOS DOCENTES 25 - 26.xlsx',
        ]);

        $grupos = (string) ($this->option('grupos') ?: $gruposDefault);
        $docentes = $this->option('docentes');
        $docentesPath = $docentes ? (string) $docentes : $docentesDefault;

        if ($grupos === '' || ! is_file($grupos)) {
            $this->error('No se encontró el Excel de grupos. Pasa --grupos=');

            return self::FAILURE;
        }

        $dryRun = ! $this->option('write');

        try {
            $summary = $this->importer->import(
                academicYearId: $yearId,
                gruposPath: $grupos,
                docentesPath: is_file($docentesPath) ? $docentesPath : null,
                dryRun: $dryRun,
            );
        } catch (\App\Exceptions\ScheduleImportBlockedException $e) {
            $this->error($e->getMessage());
            $this->printSummary($e->summary->toArray(), $dryRun);

            return self::FAILURE;
        } catch (\Throwable $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        $data = $summary->toArray();
        $this->printSummary($data, $dryRun);

        return $summary->canApply || $dryRun ? self::SUCCESS : self::FAILURE;
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function printSummary(array $data, bool $dryRun): void
    {
        $this->info($dryRun ? 'Simulación (dry-run). Usa --write para persistir.' : 'Importación aplicada.');
        $this->line('planned: '.$data['planned']);
        $this->line('created: '.$data['created']);
        $this->line('skipped: '.$data['skipped']);
        $this->line('teachers_assigned: '.$data['teachers_assigned']);
        $this->line('can_apply: '.(($data['can_apply'] ?? false) ? 'yes' : 'no'));

        if (! empty($data['workshop_sheets'])) {
            $this->line('Hojas de taller:');
            foreach ($data['workshop_sheets'] as $sheet) {
                $this->line('  - '.$sheet);
            }
        }

        if (! empty($data['unmatched_subjects'])) {
            $this->warn('Materias no reconocidas: '.implode(', ', array_slice($data['unmatched_subjects'], 0, 25)));
        }

        if (! empty($data['unmatched_teachers'])) {
            $this->warn('Docentes no reconocidos: '.implode(', ', array_slice($data['unmatched_teachers'], 0, 25)));
        }

        if (! empty($data['conflicts'])) {
            $this->warn('Conflictos:');
            foreach (array_slice($data['conflicts'], 0, 15) as $conflict) {
                $this->line('  - '.($conflict['type'] ?? '').' '.$conflict['day'].' '.$conflict['start_time'].' · '.$conflict['label']);
            }
        }
    }

    /**
     * @param  list<string>  $paths
     */
    private function firstExisting(array $paths): string
    {
        foreach ($paths as $path) {
            if (is_file($path)) {
                return $path;
            }
        }

        return $paths[0] ?? '';
    }
}

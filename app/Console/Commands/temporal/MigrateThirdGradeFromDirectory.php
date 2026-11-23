<?php

namespace App\Console\Commands\temporal;

use App\Models\AcademicYear;
use Illuminate\Console\Command;

/**
 * Load 3° tutors and address from the third-grade directory.
 */
class MigrateThirdGradeFromDirectory extends Command
{
    protected $signature = 'admissions:migrate-third-directory
                            {--file= : Ruta al Excel (default: storage/app/temp/listasExcel/DIRECTORIO TERCER GRADO 2026-2027.xlsx)}
                            {--year= : ID del ciclo 2026-2027}
                            {--write : Aplica los cambios. Sin esta opción solo compara e imprime}';

    protected $description = 'Pasa a 3° el domicilio y el tutor principal del directorio (match por CURP del alumno). No toca al secundario: lo lista al final para comparar a mano. Deja pendiente al tutor principal ya ligado en 1° o 2°.';

    public function __construct(
        private readonly MigrateThirdGradeFromDirectoryService $service
    ) {
        parent::__construct();
    }

    public function handle(): int
    {
        @ini_set('memory_limit', '1024M');

        $yearId = $this->resolveYearId((int) $this->option('year'));
        if ($yearId <= 0) {
            $this->error('No se encontró el ciclo 2026-2027.');

            return self::FAILURE;
        }

        $path = (string) ($this->option('file') ?: MigrateThirdGradeFromDirectoryService::defaultPath());
        if (! is_file($path)) {
            $this->error('No se encontró el Excel: '.$path);

            return self::FAILURE;
        }

        $write = (bool) $this->option('write');
        $this->info($write
            ? 'Aplicando domicilio y tutor principal de 3° desde el Excel…'
            : 'Comparación. Nada se escribe. Usa --write para aplicar.');
        $this->comment('El domicilio se guarda como viene en cada celda. El Excel no trae código postal ni estado: al crear uno nuevo se usa C.P. 00000 y estado Oaxaca.');
        $this->comment('El tutor secundario no se modifica. Si el principal no trae CURP, no se agrega. Esas listas quedan al final.');

        $summary = $write
            ? $this->service->apply($path, $yearId)
            : $this->service->preview($path, $yearId);

        $this->newLine();
        $this->info('Ciclo '.$summary['academic_year_label'].' | hoja '.$summary['sheet']);
        $complete = count(array_filter($summary['plans'], fn (array $row) => ($row['completeness'] ?? '') === 'completo'));
        $review = $summary['secondary_review'];
        $already = count(array_filter($review, fn (array $row) => str_starts_with($row['situation'], 'ya tiene')));
        $missing = count(array_filter($review, fn (array $row) => $row['situation'] === 'no tiene'));

        $this->table(
            ['Concepto', 'Cantidad'],
            [
                ['Filas en Excel', $summary['excel_rows']],
                ['Inscritos activos 3°', $summary['db_students']],
                [$write ? 'Aplicados' : 'Se aplicarían', $write ? $summary['applied'] : count($summary['plans'])],
                ['  → Excel completo', $complete],
                ['  → Excel parcial', count($summary['plans']) - $complete],
                ['Secundarios a comparar', count($review)],
                ['  → ya tiene en la base', $already],
                ['  → no tiene en la base', $missing],
                ['Pendientes (tutor principal de 1° o 2°)', count($summary['pending_lower'])],
                ['Tutor principal sin CURP (no se agrega)', count($summary['missing_tutor_curp'])],
                ['En Excel y no en 3°', count($summary['unmatched'])],
                ['En 3° y no en Excel', count($summary['only_in_db'])],
                ['Problemas', count($summary['problems'])],
            ]
        );

        $this->printPlans($summary['plans']);
        $this->printList('PENDIENTES — el tutor principal está ligado a 1° o 2° y no se toca', $summary['pending_lower']);
        $this->printList('EN EXCEL Y NO EN 3° — la CURP del aspirante no está inscrita', $summary['unmatched']);
        $this->printList('EN 3° Y NO EN EXCEL — inscritos activos sin fila', $summary['only_in_db']);
        $this->printList('PROBLEMAS', $summary['problems']);
        $this->printSecondaryReview($summary['secondary_review']);
        $this->printMissingTutorCurp($summary['missing_tutor_curp']);

        if (! $write) {
            $this->newLine();
            $this->comment('Nada se escribió. Revisa pendientes y notas de baja antes de correr con --write.');
        }

        return ($summary['problems'] ?? []) === [] ? self::SUCCESS : self::FAILURE;
    }

    /**
     * @param  list<array<string, mixed>>  $plans
     */
    private function printPlans(array $plans): void
    {
        $this->newLine();
        $this->warn('=== CAMBIOS — '.count($plans).' ===');
        if ($plans === []) {
            $this->line('  Ninguno.');

            return;
        }

        $this->table(
            ['Fila', 'Alumno', 'Datos', 'Faltó', 'Modo', 'Principal Excel', 'Domicilio', 'Nota'],
            array_map(function (array $row) {
                $missing = $row['missing'] ?? [];

                return [
                    $row['excel_row'],
                    $row['student'],
                    ($row['completeness'] ?? 'parcial') === 'completo' ? 'completo' : 'parcial',
                    $missing === [] ? '—' : implode(', ', $missing),
                    $row['mode'],
                    $row['after'],
                    $row['address'],
                    ($row['note'] ?? '') !== '' ? $row['note'] : '—',
                ];
            }, $plans)
        );
    }

    /**
     * @param  list<array<string, string>>  $rows
     */
    private function printSecondaryReview(array $rows): void
    {
        $this->newLine();
        $this->warn('=== TUTORES SECUNDARIOS — comparar a mano, no se modifican — '.count($rows).' ===');
        if ($rows === []) {
            $this->line('  Ninguno.');

            return;
        }

        $this->table(
            ['Fila', 'Grupo', 'Alumno', 'En la base', 'En el Excel', 'Situación'],
            array_map(fn (array $row) => [
                $row['excel_row'],
                $row['group'] !== '' ? $row['group'] : '—',
                $row['student'],
                $row['db_secondary'],
                $row['excel_secondary'],
                $row['situation'],
            ], $rows)
        );
    }

    /**
     * @param  list<array<string, string>>  $rows
     */
    private function printMissingTutorCurp(array $rows): void
    {
        $this->newLine();
        $this->warn('=== TUTOR PRINCIPAL SIN CURP — no se agrega — '.count($rows).' ===');
        if ($rows === []) {
            $this->line('  Ninguno.');

            return;
        }

        $this->table(
            ['Fila', 'Grupo', 'Alumno', 'Tutor en Excel', 'Teléfono', 'Parentesco', 'Motivo'],
            array_map(fn (array $row) => [
                $row['excel_row'] ?? '—',
                ($row['group'] ?? '') !== '' ? $row['group'] : '—',
                $row['student'] ?? '—',
                $row['tutor'] ?? '—',
                $row['phone'] ?? '—',
                $row['kinship'] ?? '—',
                $row['reason'] ?? '',
            ], $rows)
        );
    }

    /**
     * @param  list<array<string, string>>  $rows
     */
    private function printList(string $title, array $rows): void
    {
        $this->newLine();
        $this->warn('=== '.$title.' — '.count($rows).' ===');
        if ($rows === []) {
            $this->line('  Ninguno.');

            return;
        }

        foreach ($rows as $index => $row) {
            $this->line(sprintf(
                '  %d. fila %s | %s | CURP %s | %s',
                $index + 1,
                $row['excel_row'] ?? '—',
                $row['student'] ?? '—',
                ($row['curp'] ?? '') !== '' ? $row['curp'] : '—',
                $row['reason'] ?? ''
            ));
        }
    }

    private function resolveYearId(int $yearId): int
    {
        $query = AcademicYear::query()->where('year_start', '2026')->where('year_end', '2027');
        if ($yearId > 0) {
            $query->whereKey($yearId);
        }

        return (int) ($query->value('id') ?? 0);
    }
}

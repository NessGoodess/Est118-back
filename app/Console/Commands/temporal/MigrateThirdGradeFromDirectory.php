<?php

namespace App\Console\Commands\temporal;

use App\Models\AcademicYear;
use Illuminate\Console\Command;

/**
 * Third-grade directory: add missing secondary tutors only (never touch primary).
 */
class MigrateThirdGradeFromDirectory extends Command
{
    protected $signature = 'admissions:migrate-third-directory
                            {--file= : Ruta al Excel (default: storage/app/temp/listasExcel/DIRECTORIO TERCER GRADO 2026-2027.xlsx)}
                            {--year= : ID del ciclo 2026-2027}
                            {--write : Solo agrega tutores secundarios faltantes. Sin esta opción solo imprime}';

    protected $description = '3°: solo secundarios. No toca principales ni secundarios existentes. Match por nombre+tel/correo.';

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
            ? 'Agregando solo secundarios faltantes (sin choques)…'
            : 'Vista previa de secundarios. Nada se escribe. Usa --write para agregar.');
        $this->comment('No se toca tutor principal ni domicilio.');
        $this->comment('Si ya tiene secundario: no se modifica (si Excel difiere, se lista al final).');
        $this->comment('Match por nombre + teléfono y/o correo; si coincide con tutor de otro alumno, se bloquea.');

        $summary = $write
            ? $this->service->apply($path, $yearId)
            : $this->service->preview($path, $yearId);

        $this->newLine();
        $this->info('Ciclo '.$summary['academic_year_label'].' | hoja '.$summary['sheet']);
        $this->table(
            ['Concepto', 'Cantidad'],
            [
                ['Filas en Excel', $summary['excel_rows']],
                ['Inscritos activos 3°', $summary['db_students']],
                [$write ? 'Secundarios agregados' : 'Secundarios se agregarían', $write ? $summary['applied'] : $summary['would_add_secondary']],
                ['Ya tenían secundario', count($summary['secondary_already_has'])],
                ['Bloqueados (match con otro alumno)', count($summary['secondary_blocked_match'])],
                ['Ambiguos (solo nombre / varios matches)', count($summary['secondary_ambiguous'])],
                ['Excel sin secundario', count($summary['secondary_excel_missing'])],
                ['En Excel y no en 3°', count($summary['unmatched'])],
                ['En 3° y no en Excel', count($summary['only_in_db'])],
                ['Problemas', count($summary['problems'])],
            ]
        );

        $this->printSecondaryList(
            $write ? 'SECUNDARIOS AGREGADOS / SE AGREGARÍAN' : 'SECUNDARIOS QUE SE AGREGARÍAN',
            $summary['secondary_would_add']
        );
        $this->printSecondaryList('YA TENÍAN SECUNDARIO (Excel difiere si aplica)', $summary['secondary_already_has']);
        $this->printSecondaryList('BLOQUEADOS — match con tutor de otro alumno', $summary['secondary_blocked_match']);
        $this->printSecondaryList('AMBIGUOS — no se inventa el enlace', $summary['secondary_ambiguous']);
        $this->printSecondaryList('EXCEL SIN SECUNDARIO', $summary['secondary_excel_missing']);
        $this->printList('EN EXCEL Y NO EN 3°', $summary['unmatched']);
        $this->printList('EN 3° Y NO EN EXCEL', $summary['only_in_db']);
        $this->printList('PROBLEMAS', $summary['problems']);

        if (! $write) {
            $this->newLine();
            $this->comment('Nada se escribió. Con --write solo se agregan secundarios faltantes sin choque.');
        }

        return ($summary['problems'] ?? []) === [] ? self::SUCCESS : self::FAILURE;
    }

    /**
     * @param  list<array<string, mixed>>  $rows
     */
    private function printSecondaryList(string $title, array $rows): void
    {
        $this->newLine();
        $this->warn('=== '.$title.' — '.count($rows).' ===');
        if ($rows === []) {
            $this->line('  Ninguno.');

            return;
        }

        $this->table(
            ['Fila', 'Grupo', 'Alumno', 'Secundario BD', 'Secundario Excel', 'Situación', 'Motivo'],
            array_map(fn (array $row) => [
                $row['excel_row'] ?? '—',
                ($row['group'] ?? '') !== '' ? $row['group'] : '—',
                $row['student'] ?? '—',
                $row['db_secondary'] ?? '—',
                $row['excel_secondary'] ?? '—',
                $row['situation'] ?? '—',
                $row['reason'] ?? (($row['diffs'] ?? []) === [] ? '—' : 'Diffs: '.implode(', ', $row['diffs'])),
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

<?php

namespace App\Console\Commands\temporal;

use App\Models\AcademicYear;
use Illuminate\Console\Command;

/**
 * Compare 3° directory Excel with the database; optionally add missing secondary tutors.
 */
class MigrateThirdGradeFromDirectory extends Command
{
    protected $signature = 'admissions:migrate-third-directory
                            {--file= : Ruta al Excel (default: storage/app/temp/listasExcel/DIRECTORIO TERCER GRADO 2026-2027.xlsx)}
                            {--year= : ID del ciclo 2026-2027}
                            {--write : Solo agrega tutores secundarios faltantes. Sin esta opción solo compara e imprime}';

    protected $description = 'Compara tutor principal y domicilio de 3° con el Excel. Lista pendientes de 1°/2°. Agrega secundarios solo si el alumno no tiene. Al final compara principales sin CURP.';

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
            ? 'Comparando y agregando solo secundarios faltantes…'
            : 'Comparación. Nada se escribe. Usa --write para agregar secundarios faltantes.');
        $this->comment('Tutor principal y domicilio: solo se comparan (coinciden / no coinciden).');
        $this->comment('Pendientes ligados a 1° o 2°: solo se listan.');
        $this->comment('Secundarios: si ya tiene, no se toca; si no tiene y el Excel trae uno, se agrega con --write.');

        $summary = $write
            ? $this->service->apply($path, $yearId)
            : $this->service->preview($path, $yearId);

        $primary = $summary['primary_compare'];
        $address = $summary['address_compare'];
        $review = $summary['secondary_review'];
        $primaryOk = count(array_filter($primary, fn (array $row) => $row['match'] === 'coinciden'));
        $addressOk = count(array_filter($address, fn (array $row) => $row['match'] === 'coinciden'));
        $already = count(array_filter($review, fn (array $row) => $row['situation'] === 'ya tiene'));
        $toAdd = count(array_filter($review, fn (array $row) => in_array($row['situation'], ['se agregaría', 'agregado'], true)));
        $others = count(array_filter($review, fn (array $row) => ($row['other_tutors'] ?? '—') !== '—'));

        $this->newLine();
        $this->info('Ciclo '.$summary['academic_year_label'].' | hoja '.$summary['sheet']);
        $this->table(
            ['Concepto', 'Cantidad'],
            [
                ['Filas en Excel', $summary['excel_rows']],
                ['Inscritos activos 3°', $summary['db_students']],
                ['Principal: coinciden', $primaryOk],
                ['Principal: no coinciden', count($primary) - $primaryOk],
                ['Domicilio: coinciden', $addressOk],
                ['Domicilio: no coinciden', count($address) - $addressOk],
                ['Secundarios ya tiene', $already],
                [$write ? 'Secundarios agregados' : 'Secundarios se agregarían', $write ? $summary['applied'] : $toAdd],
                ['Con otros tutores (ni principal ni secundario)', $others],
                ['Pendientes (ligado a 1° o 2°)', count($summary['pending_lower'])],
                ['Principal sin CURP (comparados al final)', count($summary['missing_tutor_curp'])],
                ['En Excel y no en 3°', count($summary['unmatched'])],
                ['En 3° y no en Excel', count($summary['only_in_db'])],
                ['Problemas', count($summary['problems'])],
            ]
        );

        $this->printCompare('TUTORES PRINCIPALES', $primary);
        $this->printCompare('DOMICILIOS', $address);
        $this->printList('PENDIENTES — tutor ligado a 1° o 2° (solo lista)', $summary['pending_lower']);
        $this->printList('EN EXCEL Y NO EN 3°', $summary['unmatched']);
        $this->printList('EN 3° Y NO EN EXCEL', $summary['only_in_db']);
        $this->printList('PROBLEMAS', $summary['problems']);
        $this->printSecondaryReview($review);
        $this->printMissingTutorCurp($summary['missing_tutor_curp']);

        if (! $write) {
            $this->newLine();
            $this->comment('Nada se escribió. Con --write solo se agregan secundarios faltantes.');
        }

        return ($summary['problems'] ?? []) === [] ? self::SUCCESS : self::FAILURE;
    }

    /**
     * @param  list<array<string, mixed>>  $rows
     */
    private function printCompare(string $title, array $rows): void
    {
        $this->newLine();
        $this->warn('=== '.$title.' — '.count($rows).' ===');
        if ($rows === []) {
            $this->line('  Ninguno.');

            return;
        }

        $this->table(
            ['Fila', 'Grupo', 'Alumno', 'En la base', 'En el Excel', 'Resultado', 'Diffs'],
            array_map(fn (array $row) => [
                $row['excel_row'],
                $row['group'] !== '' ? $row['group'] : '—',
                $row['student'],
                $row['db'],
                $row['excel'],
                $row['match'],
                ($row['diffs'] ?? []) === [] ? '—' : implode(', ', $row['diffs']),
            ], $rows)
        );
    }

    /**
     * @param  list<array<string, mixed>>  $rows
     */
    private function printSecondaryReview(array $rows): void
    {
        $this->newLine();
        $this->warn('=== TUTORES SECUNDARIOS — '.count($rows).' ===');
        if ($rows === []) {
            $this->line('  Ninguno.');

            return;
        }

        $this->table(
            ['Fila', 'Grupo', 'Alumno', 'Secundario BD', 'Secundario Excel', 'Otros tutores', 'Situación'],
            array_map(fn (array $row) => [
                $row['excel_row'],
                $row['group'] !== '' ? $row['group'] : '—',
                $row['student'],
                $row['db_secondary'],
                $row['excel_secondary'],
                $row['other_tutors'] ?? '—',
                $row['situation'],
            ], $rows)
        );
    }

    /**
     * @param  list<array<string, mixed>>  $rows
     */
    private function printMissingTutorCurp(array $rows): void
    {
        $this->newLine();
        $this->warn('=== TUTOR PRINCIPAL SIN CURP — comparar con la base — '.count($rows).' ===');
        if ($rows === []) {
            $this->line('  Ninguno.');

            return;
        }

        $this->table(
            ['Fila', 'Grupo', 'Alumno', 'En la base', 'En el Excel', 'Resultado', 'Diffs', 'Motivo'],
            array_map(fn (array $row) => [
                $row['excel_row'] ?? '—',
                ($row['group'] ?? '') !== '' ? $row['group'] : '—',
                $row['student'] ?? '—',
                $row['db'] ?? '—',
                $row['excel'] ?? '—',
                $row['match'] ?? '—',
                ($row['diffs'] ?? []) === [] ? '—' : implode(', ', $row['diffs']),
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

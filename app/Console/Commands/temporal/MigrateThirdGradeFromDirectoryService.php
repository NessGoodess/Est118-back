<?php

namespace App\Console\Commands\temporal;

use App\Enums\EnrollmentStatus;
use App\Models\AcademicYear;
use App\Models\Enrollment;
use App\Models\GradeLevel;
use App\Models\Guardian;
use App\Models\Profile;
use App\Models\Student;
use App\Services\People\StudentGuardianPrimaryService;
use App\Support\Curp;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;
use RuntimeException;
use Throwable;

/**
 * Third-grade directory Excel: secondary tutors only.
 * Does not create/update/compare primary tutors or addresses.
 */
class MigrateThirdGradeFromDirectoryService
{
    public const DEFAULT_RELATIVE = 'temp/listasExcel/DIRECTORIO TERCER GRADO 2026-2027.xlsx';

    public function __construct(
        private readonly StudentGuardianPrimaryService $roles,
    ) {}

    public static function defaultPath(): string
    {
        return storage_path('app/'.self::DEFAULT_RELATIVE);
    }

    /**
     * @return array<string, mixed>
     */
    public function preview(string $path, int $academicYearId): array
    {
        return $this->run($path, $academicYearId, write: false);
    }

    /**
     * @return array<string, mixed>
     */
    public function apply(string $path, int $academicYearId): array
    {
        return $this->run($path, $academicYearId, write: true);
    }

    /**
     * @return array<string, mixed>
     */
    private function run(string $path, int $academicYearId, bool $write): array
    {
        if (! is_file($path)) {
            throw new RuntimeException('No se encontró el Excel: '.$path);
        }

        $year = AcademicYear::query()->find($academicYearId);
        if (! $year) {
            throw new RuntimeException('No existe el ciclo escolar indicado.');
        }

        $third = $this->findGrade('3');
        if (! $third) {
            throw new RuntimeException('No existe el grado 3° en el catálogo.');
        }

        [$sheetName, $rows] = $this->readRows($path);
        $enrollments = $this->enrollments($year->id, (int) $third->id);
        $byStudentCurp = [];
        foreach ($enrollments as $enrollment) {
            $curp = Curp::normalize((string) $enrollment->student?->profile?->national_id);
            if ($curp !== '') {
                $byStudentCurp[$curp][] = $enrollment;
            }
        }

        $wouldAdd = [];
        $alreadyHas = [];
        $blockedMatch = [];
        $ambiguous = [];
        $excelMissing = [];
        $unmatched = [];
        $problems = [];
        $usedEnrollmentIds = [];
        $applied = 0;

        foreach ($rows as $row) {
            $studentCurp = Curp::normalize($row['curp'] ?? '');
            $found = $studentCurp !== '' ? ($byStudentCurp[$studentCurp] ?? []) : [];
            if (count($found) !== 1) {
                $unmatched[] = [
                    'excel_row' => $row['row'],
                    'student' => $row['student_name'],
                    'curp' => $studentCurp,
                    'reason' => $studentCurp === ''
                        ? 'La fila no trae CURP del alumno.'
                        : (count($found) === 0
                            ? 'No hay inscrito activo de 3° con esa CURP.'
                            : 'La CURP del alumno está repetida en varios inscritos de 3°.'),
                ];

                continue;
            }

            /** @var Enrollment $enrollment */
            $enrollment = $found[0];
            $usedEnrollmentIds[(int) $enrollment->id] = true;
            $student = $enrollment->student;
            $student->loadMissing('guardians.profile');
            $group = (string) ($row['group'] ?? $enrollment->classGroup?->name ?? '');

            $plan = $this->planSecondary($student, $row, $group);
            $bucket = $plan['bucket'];
            $report = $plan['report'];

            match ($bucket) {
                'would_add' => $wouldAdd[] = $report,
                'already_has' => $alreadyHas[] = $report,
                'blocked_match' => $blockedMatch[] = $report,
                'ambiguous' => $ambiguous[] = $report,
                'excel_missing' => $excelMissing[] = $report,
                default => null,
            };

            if ($write && isset($plan['write'])) {
                try {
                    DB::transaction(function () use ($plan) {
                        ($plan['write'])();
                    });
                    $applied++;
                    $last = array_key_last($wouldAdd);
                    if ($last !== null) {
                        $wouldAdd[$last]['situation'] = 'agregado';
                    }
                } catch (Throwable $exception) {
                    $problems[] = [
                        'excel_row' => $row['row'],
                        'student' => $this->personName($student->profile),
                        'curp' => $studentCurp,
                        'reason' => $exception->getMessage(),
                    ];
                }
            }
        }

        foreach ($enrollments as $enrollment) {
            if (isset($usedEnrollmentIds[(int) $enrollment->id])) {
                continue;
            }
            $student = $enrollment->student;
            if (! $student) {
                continue;
            }
            $student->loadMissing('guardians.profile');
            $plan = $this->planSecondary(
                $student,
                null,
                (string) ($enrollment->classGroup?->name ?? ''),
            );
            if ($plan['bucket'] === 'already_has') {
                $alreadyHas[] = $plan['report'];
            } elseif ($plan['bucket'] === 'excel_missing') {
                $excelMissing[] = $plan['report'];
            }
        }

        $secondaryReview = array_merge($wouldAdd, $alreadyHas, $blockedMatch, $ambiguous, $excelMissing);

        return [
            'dry_run' => ! $write,
            'sheet' => $sheetName,
            'academic_year_label' => trim($year->year_start.'-'.$year->year_end),
            'excel_rows' => count($rows),
            'db_students' => $enrollments->count(),
            'secondary_would_add' => $wouldAdd,
            'secondary_already_has' => $alreadyHas,
            'secondary_blocked_match' => $blockedMatch,
            'secondary_ambiguous' => $ambiguous,
            'secondary_excel_missing' => $excelMissing,
            'secondary_review' => $secondaryReview,
            'unmatched' => $unmatched,
            'only_in_db' => $this->onlyInDatabase($enrollments, $usedEnrollmentIds),
            'problems' => $problems,
            'applied' => $write ? $applied : 0,
            'would_add_secondary' => count(array_filter(
                $wouldAdd,
                fn (array $row) => in_array($row['situation'], ['se agregaría', 'agregado'], true)
            )),
        ];
    }

    /**
     * @param  array<string, string>|null  $row
     * @return array{bucket: string, report: array<string, mixed>, write?: callable}
     */
    private function planSecondary(Student $student, ?array $row, string $group): array
    {
        $dbSecondary = $this->dbSecondaryLabel($student);
        $excel = $row !== null && $this->hasSecondary($row) ? $this->excelSecondarySnapshot($row) : '';
        $baseReport = [
            'excel_row' => $row['row'] ?? '—',
            'group' => $group,
            'student' => $this->personName($student->profile),
            'db_secondary' => $dbSecondary !== '' ? $dbSecondary : 'no tiene',
            'excel_secondary' => $excel !== '' ? $excel : 'no viene en el Excel',
            'other_tutors' => $this->otherTutorsLabel($student) ?: '—',
            'diffs' => [],
            'reason' => '',
            'situation' => '',
        ];

        if ($dbSecondary !== '') {
            $diffs = [];
            if ($row !== null && $this->hasSecondary($row)) {
                $diffs = $this->secondaryDiffs($student, $row);
            }
            $baseReport['diffs'] = $diffs;
            $baseReport['situation'] = $diffs === [] ? 'ya tiene' : 'ya tiene (Excel difiere)';
            $baseReport['reason'] = $diffs === []
                ? 'El alumno ya tiene tutor secundario; no se modifica.'
                : 'El alumno ya tiene tutor secundario; el Excel difiere ('.implode(', ', $diffs).'). No se toca.';

            return ['bucket' => 'already_has', 'report' => $baseReport];
        }

        if ($row === null || ! $this->hasSecondary($row)) {
            $baseReport['situation'] = 'Excel sin secundario';
            $baseReport['reason'] = 'No hay secundario en el Excel (o el alumno no aparece en Excel).';

            return ['bucket' => 'excel_missing', 'report' => $baseReport];
        }

        $match = $this->matchExistingGuardian($row);
        if ($match['status'] === 'ambiguous') {
            $baseReport['situation'] = 'ambiguo';
            $baseReport['reason'] = $match['reason'];

            return ['bucket' => 'ambiguous', 'report' => $baseReport];
        }

        if ($match['status'] === 'blocked') {
            $baseReport['situation'] = 'bloqueado por match';
            $baseReport['reason'] = $match['reason'];
            $baseReport['matched_guardian'] = $match['label'] ?? '';

            return ['bucket' => 'blocked_match', 'report' => $baseReport];
        }

        $baseReport['situation'] = 'se agregaría';
        $baseReport['reason'] = $match['status'] === 'exact'
            ? 'Coincide con un tutor existente sin alumnos; se enlazaría.'
            : 'Sin match; se crearía secundario nuevo.';

        return [
            'bucket' => 'would_add',
            'report' => $baseReport,
            'write' => function () use ($student, $row, $match) {
                $this->addSecondary($student, $row, $match['guardian'] ?? null);
            },
        ];
    }

    /**
     * @param  array<string, string>  $row
     * @return array{status: 'exact'|'create'|'blocked'|'ambiguous', reason: string, guardian?: Guardian|null, label?: string}
     */
    private function matchExistingGuardian(array $row): array
    {
        $nameKey = $this->normalizeKey($this->excelSecondaryName($row));
        $phone = $this->digits((string) ($row['s_phone'] ?? ''));
        $email = $this->normalizeEmail((string) ($row['s_email'] ?? ''));

        if ($nameKey === '') {
            return [
                'status' => 'ambiguous',
                'reason' => 'El secundario del Excel no trae nombre usable.',
            ];
        }

        $byName = Guardian::query()
            ->with(['profile', 'students'])
            ->whereHas('profile', fn ($query) => $query->whereNotNull('first_name'))
            ->get()
            ->filter(function (Guardian $guardian) use ($nameKey) {
                return $guardian->profile
                    && $this->normalizeKey($this->personName($guardian->profile)) === $nameKey;
            })
            ->values();

        // Name only in Excel: if anyone shares the name, do not invent; otherwise create.
        if ($phone === null && $email === null) {
            if ($byName->isNotEmpty()) {
                return [
                    'status' => 'ambiguous',
                    'reason' => 'Solo hay nombre en Excel y ya existe alguien con ese nombre; sin teléfono/correo no se enlaza.',
                ];
            }

            return [
                'status' => 'create',
                'reason' => 'Sin teléfono/correo y sin homónimo; se crearía secundario nuevo.',
                'guardian' => null,
            ];
        }

        $candidates = $byName->filter(function (Guardian $guardian) use ($phone, $email) {
            $profile = $guardian->profile;
            $phoneOk = $phone === null || $this->digits((string) $profile->phone_number) === $phone;
            $emailOk = $email === null || $this->normalizeEmail((string) $profile->email) === $email;
            if ($phone !== null && $email !== null) {
                return $phoneOk && $emailOk;
            }
            if ($phone !== null) {
                return $phoneOk;
            }

            return $emailOk;
        })->values();

        if ($candidates->isEmpty()) {
            return [
                'status' => 'create',
                'reason' => 'Sin match; se crearía secundario nuevo.',
                'guardian' => null,
            ];
        }

        if ($candidates->count() > 1) {
            return [
                'status' => 'ambiguous',
                'reason' => 'Hay varios tutores con el mismo nombre y teléfono/correo; no se enlaza automáticamente.',
            ];
        }

        /** @var Guardian $matched */
        $matched = $candidates->first();
        if ($matched->students->isNotEmpty()) {
            $labels = $matched->students
                ->map(fn (Student $student) => $this->personName($student->profile))
                ->filter()
                ->implode(', ');

            return [
                'status' => 'blocked',
                'reason' => 'Coincide con tutor ya ligado a otro(s) alumno(s)'
                    .($labels !== '' ? ': '.$labels : '')
                    .'. No se agrega.',
                'guardian' => $matched,
                'label' => $this->personName($matched->profile),
            ];
        }

        return [
            'status' => 'exact',
            'reason' => 'Coincide con tutor existente sin alumnos.',
            'guardian' => $matched,
            'label' => $this->personName($matched->profile),
        ];
    }

    /**
     * @param  array<string, string>  $row
     * @return list<string>
     */
    private function secondaryDiffs(Student $student, array $row): array
    {
        $current = $student->guardians->first(fn (Guardian $guardian) => (bool) ($guardian->pivot->is_secondary ?? false));
        if (! $current?->profile) {
            return [];
        }

        $diffs = [];
        if ($this->normalizeKey($this->personName($current->profile)) !== $this->normalizeKey($this->excelSecondaryName($row))) {
            $diffs[] = 'nombre';
        }
        $dbPhone = $this->digits((string) $current->profile->phone_number);
        $excelPhone = $this->digits((string) ($row['s_phone'] ?? ''));
        if ($excelPhone !== null && $dbPhone !== $excelPhone) {
            $diffs[] = 'teléfono';
        }
        $excelEmail = $this->normalizeEmail((string) ($row['s_email'] ?? ''));
        if ($excelEmail !== null && $this->normalizeEmail((string) $current->profile->email) !== $excelEmail) {
            $diffs[] = 'correo';
        }
        $dbKin = $this->normalizeKey((string) ($current->pivot->relationship ?? $current->Kinship ?? ''));
        $excelKin = $this->normalizeKey((string) ($row['s_kinship'] ?? ''));
        if ($excelKin !== '' && $dbKin !== $excelKin) {
            $diffs[] = 'parentesco';
        }

        return $diffs;
    }

    /**
     * @param  array<string, string>  $row
     */
    private function addSecondary(Student $student, array $row, ?Guardian $existing): void
    {
        $student->loadMissing('guardians.profile');
        if ($student->guardians->contains(fn (Guardian $guardian) => (bool) ($guardian->pivot->is_secondary ?? false))) {
            return;
        }

        $kinship = $this->present((string) ($row['s_kinship'] ?? ''));
        $phone = $this->digits((string) ($row['s_phone'] ?? ''));
        $email = $this->normalizeEmail((string) ($row['s_email'] ?? ''));

        if ($existing) {
            $this->linkRole($student, $existing, $kinship !== '' ? $kinship : null);
            $this->roles->normalizeRoles((int) $student->id);

            return;
        }

        $profile = Profile::query()->create([
            'first_name' => $this->present((string) $row['s_name']) ?: 'NO_ESPECIFICADO',
            'last_name' => $this->present((string) $row['s_paterno']) ?: 'NO_ESPECIFICADO',
            'second_last_name' => $this->present((string) $row['s_materno']) ?: null,
            'national_id' => SyncDirectoryDetailsService::unspecifiedCurp(),
            'phone_number' => $phone,
            'email' => $email,
            'gender' => 'O',
        ]);
        $guardian = Guardian::query()->create([
            'profile_id' => $profile->id,
            'Kinship' => $kinship !== '' ? $kinship : null,
        ]);
        $this->linkRole($student, $guardian, $kinship !== '' ? $kinship : null);
        $this->roles->normalizeRoles((int) $student->id);
    }

    private function linkRole(Student $student, Guardian $guardian, ?string $kinship): void
    {
        DB::table('guardian_student')
            ->where('student_id', $student->id)
            ->where('guardian_id', '!=', $guardian->id)
            ->update(['is_secondary' => false]);

        $pivot = [
            'is_primary' => false,
            'is_secondary' => true,
            'sort_order' => 1,
        ];
        if ($kinship !== null) {
            $pivot['relationship'] = $kinship;
        }

        $already = $student->guardians()->where('guardians.id', $guardian->id)->exists();
        if ($already) {
            $student->guardians()->updateExistingPivot($guardian->id, $pivot);
        } else {
            $student->guardians()->attach($guardian->id, $pivot);
        }
    }

    private function dbSecondaryLabel(Student $student): string
    {
        $student->loadMissing('guardians.profile');
        $labels = [];
        foreach ($student->guardians as $guardian) {
            if (! (bool) ($guardian->pivot->is_secondary ?? false)) {
                continue;
            }
            $labels[] = $this->snapshot($guardian, $student);
        }

        return implode(' ; ', $labels);
    }

    private function otherTutorsLabel(Student $student): string
    {
        $student->loadMissing('guardians.profile');
        $labels = [];
        foreach ($student->guardians as $guardian) {
            $primary = (bool) ($guardian->pivot->is_primary ?? false);
            $secondary = (bool) ($guardian->pivot->is_secondary ?? false);
            if ($primary || $secondary) {
                continue;
            }
            $labels[] = $this->snapshot($guardian, $student);
        }

        return implode(' ; ', $labels);
    }

    /**
     * @param  Collection<int, Enrollment>  $enrollments
     * @param  array<int, true>  $usedEnrollmentIds
     * @return list<array{excel_row: string, student: string, curp: string, reason: string}>
     */
    private function onlyInDatabase(Collection $enrollments, array $usedEnrollmentIds): array
    {
        $rows = [];
        foreach ($enrollments as $enrollment) {
            if (isset($usedEnrollmentIds[(int) $enrollment->id])) {
                continue;
            }
            $profile = $enrollment->student?->profile;
            $rows[] = [
                'excel_row' => '—',
                'student' => $this->personName($profile),
                'curp' => Curp::normalize((string) $profile?->national_id),
                'reason' => 'Inscrito activo en 3° y no aparece en el Excel. Grupo '.($enrollment->classGroup?->name ?: '—').'.',
            ];
        }

        usort($rows, fn (array $left, array $right) => strcmp($left['student'], $right['student']));

        return $rows;
    }

    /**
     * @return Collection<int, Enrollment>
     */
    private function enrollments(int $yearId, int $gradeId): Collection
    {
        return Enrollment::query()
            ->where('academic_year_id', $yearId)
            ->where('status', EnrollmentStatus::Active)
            ->whereHas('classGroup', fn ($query) => $query->where('grade_level_id', $gradeId))
            ->with(['student.profile', 'student.guardians.profile', 'classGroup'])
            ->get()
            ->filter(fn (Enrollment $enrollment) => $enrollment->student?->profile)
            ->values();
    }

    /**
     * @return array{0: string, 1: list<array<string, string>>}
     */
    private function readRows(string $path): array
    {
        $reader = IOFactory::createReaderForFile($path);
        $reader->setReadDataOnly(true);
        $book = $reader->load($path);

        foreach ($book->getWorksheetIterator() as $sheet) {
            $layout = $this->detectLayout($sheet);
            if ($layout === null) {
                continue;
            }

            $rows = [];
            for ($r = $layout['header_row'] + 1; $r <= $sheet->getHighestRow(); $r++) {
                $value = fn (string $key) => isset($layout['columns'][$key])
                    ? $this->cell($sheet, $layout['columns'][$key], $r)
                    : '';
                $studentName = $value('full');
                $curp = strtoupper(preg_replace('/\s+/', '', $value('curp')) ?? '');
                if ($curp === '' && $studentName === '') {
                    continue;
                }

                $rows[] = [
                    'row' => (string) $r,
                    'student_name' => $studentName,
                    'curp' => $curp,
                    'group' => $value('group'),
                    's_paterno' => $value('s_paterno'),
                    's_materno' => $value('s_materno'),
                    's_name' => $value('s_name'),
                    's_kinship' => $value('s_kinship'),
                    's_phone' => $value('s_phone'),
                    's_email' => $value('s_email'),
                ];
            }

            return [$sheet->getTitle(), $rows];
        }

        throw new RuntimeException('El Excel no tiene la hoja de 3° con domicilio, tutor principal y tutor secundario.');
    }

    /**
     * @return array{header_row: int, columns: array<string, string>}|null
     */
    private function detectLayout(Worksheet $sheet): ?array
    {
        $maxColumn = min(Coordinate::columnIndexFromString($sheet->getHighestColumn()), 60);

        for ($headerRow = 2; $headerRow <= 12; $headerRow++) {
            $headers = [];
            for ($c = 1; $c <= $maxColumn; $c++) {
                $headers[$c] = $this->headerKey($this->cell($sheet, Coordinate::stringFromColumnIndex($c), $headerRow));
            }
            $sections = $this->sectionLabels($sheet, $headerRow - 1, $maxColumn);
            $hasCurp = in_array(true, array_map(fn (string $header) => str_contains($header, 'CURP'), $headers), true);
            $hasSecondary = in_array(true, array_map(fn (string $section) => str_contains($section, 'SECUNDARIO'), $sections), true);
            if (! $hasCurp || ! $hasSecondary) {
                continue;
            }

            $columns = [];
            for ($c = 1; $c <= $maxColumn; $c++) {
                $column = Coordinate::stringFromColumnIndex($c);
                $bucket = $this->sectionBucket($sections[$c] ?? '');
                if ($bucket === 'notes') {
                    $columns['notes'] ??= $column;

                    continue;
                }
                if ($bucket === null || $headers[$c] === '') {
                    continue;
                }
                $key = $this->columnKey($bucket, $headers[$c]);
                if ($key !== null) {
                    $columns[$key] ??= $column;
                }
            }

            if (! isset($columns['curp'], $columns['s_name'])) {
                continue;
            }

            return ['header_row' => $headerRow, 'columns' => $columns];
        }

        return null;
    }

    /**
     * @return array<int, string>
     */
    private function sectionLabels(Worksheet $sheet, int $row, int $maxColumn): array
    {
        $labels = [];
        $current = '';
        for ($c = 1; $c <= $maxColumn; $c++) {
            $text = $this->headerKey($this->cell($sheet, Coordinate::stringFromColumnIndex($c), $row));
            if ($text !== '') {
                $current = $text;
            }
            $labels[$c] = $current;
        }

        return $labels;
    }

    private function sectionBucket(string $section): ?string
    {
        if (str_contains($section, 'SECUNDARIO')) {
            return 'secondary';
        }
        if (str_contains($section, 'PADRE') || str_contains($section, 'TUTOR')) {
            return 'primary';
        }
        if (str_contains($section, 'DIRECC')) {
            return 'address';
        }
        if (str_contains($section, 'ALUMNO')) {
            return 'student';
        }
        if (str_contains($section, 'OBSERV')) {
            return 'notes';
        }

        return null;
    }

    private function columnKey(string $bucket, string $header): ?string
    {
        return match ($bucket) {
            'student' => match (true) {
                str_contains($header, 'CURP') => 'curp',
                str_contains($header, 'NOMBRE COMPLETO') => 'full',
                $header === 'GRUPO' => 'group',
                default => null,
            },
            'secondary' => match (true) {
                str_contains($header, 'PATERNO') => 's_paterno',
                str_contains($header, 'MATERNO') => 's_materno',
                str_starts_with($header, 'NOMBRE') => 's_name',
                str_contains($header, 'PARENTESCO') => 's_kinship',
                str_contains($header, 'CORREO'), str_contains($header, 'EMAIL'), str_contains($header, 'MAIL') => 's_email',
                str_contains($header, 'TELEFONO'), str_contains($header, 'CONTACTO') => 's_phone',
                default => null,
            },
            default => null,
        };
    }

    private function cell(Worksheet $sheet, string $column, int $row): string
    {
        return trim((string) $sheet->getCell($column.$row)->getFormattedValue());
    }

    private function headerKey(string $value): string
    {
        $upper = mb_strtoupper($value, 'UTF-8');
        $upper = strtr($upper, [
            'Á' => 'A', 'É' => 'E', 'Í' => 'I', 'Ó' => 'O', 'Ú' => 'U', 'Ü' => 'U', 'Ñ' => 'N',
        ]);
        $folded = preg_replace('/[^A-Z0-9]+/', ' ', $upper) ?? $upper;

        return trim(preg_replace('/\s+/', ' ', $folded) ?? $folded);
    }

    /**
     * @param  array<string, string>  $row
     */
    private function hasSecondary(array $row): bool
    {
        return $this->present((string) ($row['s_name'] ?? '')) !== ''
            || $this->present((string) ($row['s_paterno'] ?? '')) !== ''
            || $this->present((string) ($row['s_materno'] ?? '')) !== '';
    }

    private function present(string $value): string
    {
        $value = trim($value);
        if ($value === '' || $value === '*' || $value === '-' || strcasecmp($value, 'N/A') === 0) {
            return '';
        }

        return $value;
    }

    private function findGrade(string $number): ?GradeLevel
    {
        foreach ([$number.'°', $number.'º', $number.'??', $number.'.', $number] as $name) {
            $found = GradeLevel::query()->where('name', $name)->first();
            if ($found) {
                return $found;
            }
        }

        return GradeLevel::query()
            ->where('name', 'like', $number.'%')
            ->orderBy('id')
            ->first();
    }

    /**
     * @param  array<string, string>  $row
     */
    private function excelSecondaryName(array $row): string
    {
        return trim(preg_replace(
            '/\s+/',
            ' ',
            $this->present((string) ($row['s_name'] ?? '')).' '.$this->present((string) ($row['s_paterno'] ?? '')).' '.$this->present((string) ($row['s_materno'] ?? ''))
        ) ?? '');
    }

    /**
     * @param  array<string, string>  $row
     */
    private function excelSecondarySnapshot(array $row): string
    {
        return trim(implode(' | ', array_filter([
            $this->excelSecondaryName($row) ?: 'sin nombre',
            'sin CURP',
            $this->digits((string) ($row['s_phone'] ?? '')) ?: 'sin tel',
            $this->normalizeEmail((string) ($row['s_email'] ?? '')) ?: null,
            $this->present((string) ($row['s_kinship'] ?? '')) ?: 'sin parentesco',
        ])));
    }

    private function snapshot(Guardian $guardian, Student $student): string
    {
        $profile = $guardian->profile;
        $pivot = $student->guardians->firstWhere('id', $guardian->id)?->pivot;
        $rel = trim((string) ($pivot->relationship ?? $guardian->Kinship ?? ''));

        return trim(implode(' | ', array_filter([
            $this->personName($profile),
            Curp::normalize((string) $profile?->national_id) ?: 'sin CURP',
            (string) ($profile?->phone_number ?: 'sin tel'),
            $rel !== '' ? $rel : 'sin parentesco',
        ])));
    }

    private function personName(?Profile $profile): string
    {
        if (! $profile) {
            return '';
        }

        return trim($profile->first_name.' '.$profile->last_name.' '.($profile->second_last_name ?? ''));
    }

    private function normalizeKey(string $value): string
    {
        return preg_replace('/[^A-Z0-9]/', '', $this->headerKey($value)) ?? '';
    }

    private function normalizeEmail(string $value): ?string
    {
        $email = strtolower(trim($value));
        if ($email === '' || ! filter_var($email, FILTER_VALIDATE_EMAIL)) {
            return null;
        }

        return $email;
    }

    private function digits(string $value): ?string
    {
        $digits = preg_replace('/\D+/', '', $value) ?? '';

        return strlen($digits) >= 8 ? $digits : null;
    }
}

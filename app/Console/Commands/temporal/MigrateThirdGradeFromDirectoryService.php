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
 * Compare 3° directory Excel against the database.
 * Primary tutor and address are compared only (coinciden / no coinciden).
 * Pending 1°/2° links are listed only.
 * Secondary tutors: add only when the student has none; already-present ones are listed.
 * Primary tutors without a usable CURP are compared to the current DB primary at the end.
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

        $lowerGradeIds = array_values(array_filter([
            $this->findGrade('1')?->id,
            $this->findGrade('2')?->id,
        ]));

        [$sheetName, $rows] = $this->readRows($path);
        $enrollments = $this->enrollments($year->id, (int) $third->id);
        $byStudentCurp = [];
        foreach ($enrollments as $enrollment) {
            $curp = Curp::normalize((string) $enrollment->student?->profile?->national_id);
            if ($curp !== '') {
                $byStudentCurp[$curp][] = $enrollment;
            }
        }

        $protectedIds = $this->protectedGuardianIds($year->id, $lowerGradeIds);

        $primaryCompare = [];
        $addressCompare = [];
        $pending = [];
        $missingCurp = [];
        $unmatched = [];
        $problems = [];
        $secondaryReview = [];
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
            $student->loadMissing('profile.address', 'guardians.profile');
            $group = (string) ($row['group'] ?? $enrollment->classGroup?->name ?? '');

            $pendingReason = $this->pendingLowerReason($student, $row, $studentCurp, $protectedIds);
            if ($pendingReason !== null) {
                $pending[] = [
                    'excel_row' => $row['row'],
                    'student' => $this->personName($student->profile),
                    'curp' => $studentCurp,
                    'reason' => $pendingReason,
                ];
            }

            $excelCurp = $this->usableTutorCurp((string) ($row['g_curp'] ?? ''), $studentCurp);
            if ($excelCurp === null) {
                $missingCurp[] = $this->missingCurpReport($student, $row, $group, $studentCurp);
            } else {
                $primaryCompare[] = $this->comparePrimary($student, $row, $group, $excelCurp);
            }

            $addressCompare[] = $this->compareAddress($student, $row, $group);

            $secondary = $this->planSecondary($student, $row, $group);
            if ($secondary !== null) {
                $secondaryReview[] = $secondary['report'];
                if ($write && ($secondary['write'] ?? null) !== null) {
                    try {
                        DB::transaction(function () use ($secondary) {
                            ($secondary['write'])();
                        });
                        $applied++;
                        $secondaryReview[array_key_last($secondaryReview)]['situation'] = 'agregado';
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
        }

        foreach ($enrollments as $enrollment) {
            if (isset($usedEnrollmentIds[(int) $enrollment->id])) {
                continue;
            }
            $review = $this->planSecondary(
                $enrollment->student,
                null,
                (string) ($enrollment->classGroup?->name ?? ''),
            );
            if ($review !== null) {
                $secondaryReview[] = $review['report'];
            }
        }

        return [
            'dry_run' => ! $write,
            'sheet' => $sheetName,
            'academic_year_label' => trim($year->year_start.'-'.$year->year_end),
            'excel_rows' => count($rows),
            'db_students' => $enrollments->count(),
            'primary_compare' => $primaryCompare,
            'address_compare' => $addressCompare,
            'pending_lower' => $pending,
            'missing_tutor_curp' => $missingCurp,
            'unmatched' => $unmatched,
            'only_in_db' => $this->onlyInDatabase($enrollments, $usedEnrollmentIds),
            'secondary_review' => $secondaryReview,
            'problems' => $problems,
            'applied' => $write ? $applied : 0,
            'would_add_secondary' => count(array_filter(
                $secondaryReview,
                fn (array $row) => in_array($row['situation'], ['se agregaría', 'agregado'], true)
            )),
        ];
    }

    /**
     * @param  array<string, string>  $row
     * @param  array<int, true>  $protectedIds
     */
    private function pendingLowerReason(Student $student, array $row, string $studentCurp, array $protectedIds): ?string
    {
        $excelCurp = $this->usableTutorCurp((string) ($row['g_curp'] ?? ''), $studentCurp);
        $current = $student->guardians->first(fn (Guardian $guardian) => (bool) ($guardian->pivot->is_primary ?? false));
        $byCurp = null;
        if ($excelCurp !== null) {
            $byCurp = Guardian::query()->with('profile')->whereHas(
                'profile',
                fn ($query) => $query->where('national_id', $excelCurp)
            )->first();
        }

        if ($byCurp && isset($protectedIds[(int) $byCurp->id])) {
            return 'La CURP del tutor principal ya pertenece a un tutor de 1° o 2° ('.$this->personName($byCurp->profile).'). Solo se lista.';
        }

        if ($current && isset($protectedIds[(int) $current->id])) {
            return 'El tutor principal actual también es tutor de 1° o 2° ('.$this->personName($current->profile).'). Solo se lista.';
        }

        return null;
    }

    /**
     * @param  array<string, string>  $row
     * @return array<string, mixed>
     */
    private function comparePrimary(Student $student, array $row, string $group, string $excelCurp): array
    {
        $current = $student->guardians->first(fn (Guardian $guardian) => (bool) ($guardian->pivot->is_primary ?? false));
        $excel = $this->excelPrimarySnapshot($row);
        if (! $current?->profile) {
            return [
                'excel_row' => $row['row'],
                'group' => $group,
                'student' => $this->personName($student->profile),
                'db' => 'sin tutor principal',
                'excel' => $excel,
                'match' => 'no coinciden',
                'diffs' => ['sin tutor principal en la base'],
            ];
        }

        $diffs = [];
        $dbName = $this->normalizeKey($this->personName($current->profile));
        $excelName = $this->normalizeKey($this->excelPrimaryName($row));
        if ($dbName !== $excelName) {
            $diffs[] = 'nombre';
        }
        if (Curp::normalize((string) $current->profile->national_id) !== $excelCurp) {
            $diffs[] = 'CURP';
        }
        $dbPhone = $this->digits((string) $current->profile->phone_number);
        $excelPhone = $this->digits((string) ($row['phone'] ?? ''));
        if ($dbPhone !== $excelPhone) {
            $diffs[] = 'teléfono';
        }
        $dbKin = $this->normalizeKey((string) ($current->pivot->relationship ?? $current->Kinship ?? ''));
        $excelKin = $this->normalizeKey((string) ($row['kinship'] ?? ''));
        if ($dbKin !== $excelKin) {
            $diffs[] = 'parentesco';
        }

        return [
            'excel_row' => $row['row'],
            'group' => $group,
            'student' => $this->personName($student->profile),
            'db' => $this->snapshot($current, $student),
            'excel' => $excel,
            'match' => $diffs === [] ? 'coinciden' : 'no coinciden',
            'diffs' => $diffs,
        ];
    }

    /**
     * @param  array<string, string>  $row
     * @return array<string, mixed>
     */
    private function compareAddress(Student $student, array $row, string $group): array
    {
        $address = $student->profile?->address;
        $excel = $this->addressLine($row);
        if (! $address) {
            return [
                'excel_row' => $row['row'],
                'group' => $group,
                'student' => $this->personName($student->profile),
                'db' => 'sin domicilio',
                'excel' => $excel !== '' ? $excel : 'sin domicilio en Excel',
                'match' => 'no coinciden',
                'diffs' => ['sin domicilio en la base'],
            ];
        }

        $pairs = [
            'tipo de vialidad' => [$this->normalizeKey((string) $address->street_type), $this->normalizeKey((string) ($row['street_type'] ?? ''))],
            'calle' => [$this->normalizeKey((string) $address->street_name), $this->normalizeKey((string) ($row['street'] ?? ''))],
            'número exterior' => [$this->normalizeKey((string) $address->house_number), $this->normalizeKey($this->present((string) ($row['exterior'] ?? '')) ?: 'SN')],
            'interior' => [$this->normalizeKey((string) ($address->unit_number ?? '')), $this->normalizeKey((string) ($row['interior'] ?? ''))],
            'tipo de asentamiento' => [$this->normalizeKey((string) $address->neighborhood_type), $this->normalizeKey((string) ($row['settlement_type'] ?? ''))],
            'colonia' => [$this->normalizeKey((string) $address->neighborhood_name), $this->normalizeKey((string) ($row['settlement'] ?? ''))],
            'municipio' => [$this->normalizeKey((string) $address->city), $this->normalizeKey((string) ($row['city'] ?? ''))],
        ];
        $diffs = [];
        foreach ($pairs as $label => [$left, $right]) {
            if ($left !== $right) {
                $diffs[] = $label;
            }
        }

        $dbLine = trim(implode(' ', array_filter([
            $address->street_type,
            $address->street_name,
            'ext '.$address->house_number,
            $address->unit_number ? 'int '.$address->unit_number : '',
            $address->neighborhood_type,
            $address->neighborhood_name,
            $address->city,
        ])));

        return [
            'excel_row' => $row['row'],
            'group' => $group,
            'student' => $this->personName($student->profile),
            'db' => $dbLine,
            'excel' => $excel,
            'match' => $diffs === [] ? 'coinciden' : 'no coinciden',
            'diffs' => $diffs,
        ];
    }

    /**
     * @param  array<string, string>  $row
     * @return array<string, mixed>
     */
    private function missingCurpReport(Student $student, array $row, string $group, string $studentCurp): array
    {
        $rawCurp = trim((string) ($row['g_curp'] ?? ''));
        $current = $student->guardians->first(fn (Guardian $guardian) => (bool) ($guardian->pivot->is_primary ?? false));
        $excel = $this->excelPrimarySnapshot($row);
        $db = $current?->profile ? $this->snapshot($current, $student) : 'sin tutor principal en la base';

        $match = 'sin tutor en la base';
        $diffs = [];
        if ($current?->profile) {
            $diffs = [];
            if ($this->normalizeKey($this->personName($current->profile)) !== $this->normalizeKey($this->excelPrimaryName($row))) {
                $diffs[] = 'nombre';
            }
            $dbPhone = $this->digits((string) $current->profile->phone_number);
            $excelPhone = $this->digits((string) ($row['phone'] ?? ''));
            if ($dbPhone !== $excelPhone) {
                $diffs[] = 'teléfono';
            }
            $dbKin = $this->normalizeKey((string) ($current->pivot->relationship ?? $current->Kinship ?? ''));
            $excelKin = $this->normalizeKey((string) ($row['kinship'] ?? ''));
            if ($dbKin !== $excelKin) {
                $diffs[] = 'parentesco';
            }
            $match = $diffs === [] ? 'coinciden (sin CURP en Excel)' : 'no coinciden';
        }

        return [
            'excel_row' => $row['row'],
            'group' => $group,
            'student' => $this->personName($student->profile),
            'curp' => $studentCurp,
            'tutor' => $this->excelPrimaryName($row) !== '' ? $this->excelPrimaryName($row) : '—',
            'phone' => $this->digits((string) ($row['phone'] ?? '')) ?? '—',
            'kinship' => $this->present((string) ($row['kinship'] ?? '')) ?: '—',
            'db' => $db,
            'excel' => $excel,
            'match' => $match,
            'diffs' => $diffs,
            'reason' => $rawCurp === ''
                ? 'Sin CURP de tutor principal. No se agrega.'
                : 'CURP de tutor inválida o igual a la del alumno ('.$rawCurp.'). No se agrega.',
        ];
    }

    /**
     * @param  array<string, string>|null  $row
     * @return array{report: array<string, mixed>, write?: callable}|null
     */
    private function planSecondary(?Student $student, ?array $row, string $group): ?array
    {
        $dbSecondary = $student ? $this->dbSecondaryLabel($student) : '';
        $other = $student ? $this->otherTutorsLabel($student) : '';
        $excel = $row !== null && $this->hasSecondary($row) ? $this->excelSecondarySnapshot($row) : '';

        if ($dbSecondary === '' && $excel === '' && $other === '') {
            return null;
        }

        $situation = match (true) {
            $student === null => 'no está en 3°',
            $dbSecondary !== '' => 'ya tiene',
            $excel !== '' => 'se agregaría',
            default => 'solo otros tutores',
        };

        $report = [
            'excel_row' => $row['row'] ?? '—',
            'group' => $group,
            'student' => $student ? $this->personName($student->profile) : ($row['student_name'] ?? '—'),
            'db_secondary' => $dbSecondary !== '' ? $dbSecondary : 'no tiene',
            'excel_secondary' => $excel !== '' ? $excel : 'no viene en el Excel',
            'other_tutors' => $other !== '' ? $other : '—',
            'situation' => $situation,
        ];

        if ($situation !== 'se agregaría' || $student === null || $row === null) {
            return ['report' => $report];
        }

        return [
            'report' => $report,
            'write' => function () use ($student, $row) {
                $this->addSecondary($student, $row);
            },
        ];
    }

    /**
     * @param  array<string, string>  $row
     */
    private function addSecondary(Student $student, array $row): void
    {
        $student->loadMissing('guardians.profile');
        if ($student->guardians->contains(fn (Guardian $guardian) => (bool) ($guardian->pivot->is_secondary ?? false))) {
            return;
        }

        $kinship = $this->present((string) ($row['s_kinship'] ?? ''));
        $phone = $this->digits((string) ($row['s_phone'] ?? ''));
        $nameKey = $this->normalizeKey($this->excelSecondaryName($row));

        $existing = null;
        if ($nameKey !== '' && $phone !== null) {
            $candidates = Guardian::query()->with('profile')->get()->filter(function (Guardian $guardian) use ($nameKey, $phone) {
                return $this->normalizeKey($this->personName($guardian->profile)) === $nameKey
                    && $this->digits((string) $guardian->profile?->phone_number) === $phone;
            })->values();
            if ($candidates->count() === 1) {
                $existing = $candidates->first();
            }
        }

        if ($existing) {
            $this->linkRole($student, $existing, primary: false, kinship: $kinship !== '' ? $kinship : null);
            $this->roles->normalizeRoles((int) $student->id);

            return;
        }

        $profile = Profile::query()->create([
            'first_name' => $this->present((string) $row['s_name']) ?: 'NO_ESPECIFICADO',
            'last_name' => $this->present((string) $row['s_paterno']) ?: 'NO_ESPECIFICADO',
            'second_last_name' => $this->present((string) $row['s_materno']) ?: null,
            'national_id' => SyncDirectoryDetailsService::unspecifiedCurp(),
            'phone_number' => $phone,
            'gender' => 'O',
        ]);
        $guardian = Guardian::query()->create([
            'profile_id' => $profile->id,
            'Kinship' => $kinship !== '' ? $kinship : null,
        ]);
        $this->linkRole($student, $guardian, primary: false, kinship: $kinship !== '' ? $kinship : null);
        $this->roles->normalizeRoles((int) $student->id);
    }

    private function linkRole(Student $student, Guardian $guardian, bool $primary, ?string $kinship): void
    {
        $column = $primary ? 'is_primary' : 'is_secondary';
        DB::table('guardian_student')
            ->where('student_id', $student->id)
            ->where('guardian_id', '!=', $guardian->id)
            ->update([$column => false]);

        $pivot = [
            'is_primary' => $primary,
            'is_secondary' => ! $primary,
            'sort_order' => $primary ? 0 : 1,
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
     * @param  list<int>  $gradeIds
     * @return array<int, true>
     */
    private function protectedGuardianIds(int $yearId, array $gradeIds): array
    {
        if ($gradeIds === []) {
            return [];
        }

        $ids = DB::table('guardian_student')
            ->join('enrollments', 'enrollments.student_id', '=', 'guardian_student.student_id')
            ->join('class_groups', 'class_groups.id', '=', 'enrollments.class_group_id')
            ->where('enrollments.academic_year_id', $yearId)
            ->where('enrollments.status', EnrollmentStatus::Active->value)
            ->whereIn('class_groups.grade_level_id', $gradeIds)
            ->distinct()
            ->pluck('guardian_student.guardian_id');

        $protected = [];
        foreach ($ids as $id) {
            $protected[(int) $id] = true;
        }

        return $protected;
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
            ->with(['student.profile.address', 'student.guardians.profile', 'classGroup'])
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
                    'street_type' => $value('street_type'),
                    'street' => $value('street'),
                    'interior' => $value('interior'),
                    'exterior' => $value('exterior'),
                    'settlement_type' => $value('settlement_type'),
                    'settlement' => $value('settlement'),
                    'city' => $value('city'),
                    'g_paterno' => $value('g_paterno'),
                    'g_materno' => $value('g_materno'),
                    'g_name' => $value('g_name'),
                    'g_curp' => strtoupper(preg_replace('/\s+/', '', $value('g_curp')) ?? ''),
                    'phone' => $value('phone'),
                    'kinship' => $value('kinship'),
                    's_paterno' => $value('s_paterno'),
                    's_materno' => $value('s_materno'),
                    's_name' => $value('s_name'),
                    's_kinship' => $value('s_kinship'),
                    's_phone' => $value('s_phone'),
                    'notes' => $value('notes'),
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

            if (! isset($columns['curp'], $columns['phone'], $columns['street'], $columns['g_name'], $columns['s_name'])) {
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
            'address' => match (true) {
                str_contains($header, 'NOMBRE DE LA VIALIDAD') => 'street',
                $header === 'VIALIDAD' => 'street_type',
                str_contains($header, 'INTERIOR') => 'interior',
                str_contains($header, 'EXTERIOR') => 'exterior',
                str_contains($header, 'NOMBRE DEL ASENTAMIENTO') => 'settlement',
                $header === 'ASENTAMIENTO' => 'settlement_type',
                str_contains($header, 'MUNICIPIO') => 'city',
                default => null,
            },
            'primary' => match (true) {
                str_contains($header, 'PATERNO') => 'g_paterno',
                str_contains($header, 'MATERNO') => 'g_materno',
                str_contains($header, 'CURP') => 'g_curp',
                str_starts_with($header, 'NOMBRE') => 'g_name',
                str_contains($header, 'PARENTESCO') => 'kinship',
                str_contains($header, 'CONTACTO'), str_contains($header, 'TELEFONO') => 'phone',
                default => null,
            },
            'secondary' => match (true) {
                str_contains($header, 'PATERNO') => 's_paterno',
                str_contains($header, 'MATERNO') => 's_materno',
                str_starts_with($header, 'NOMBRE') => 's_name',
                str_contains($header, 'PARENTESCO') => 's_kinship',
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

    private function usableTutorCurp(string $curp, string $studentCurp): ?string
    {
        $curp = Curp::normalize($curp);
        if ($curp === '' || preg_match(Curp::PATTERN, $curp) !== 1) {
            return null;
        }
        if ($studentCurp !== '' && $curp === $studentCurp) {
            return null;
        }
        if (str_starts_with($curp, 'NO_ESPECIFICADO') || str_starts_with($curp, 'TUT')) {
            return null;
        }

        return $curp;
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
    private function excelPrimaryName(array $row): string
    {
        return trim(preg_replace('/\s+/', ' ', ($row['g_name'] ?? '').' '.($row['g_paterno'] ?? '').' '.($row['g_materno'] ?? '')) ?? '');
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
    private function excelPrimarySnapshot(array $row): string
    {
        return trim(implode(' | ', array_filter([
            $this->excelPrimaryName($row) ?: 'sin nombre',
            $this->usableTutorCurp((string) ($row['g_curp'] ?? ''), '') ?: 'sin CURP',
            $this->digits((string) ($row['phone'] ?? '')) ?: 'sin tel',
            $this->present((string) ($row['kinship'] ?? '')) ?: 'sin parentesco',
        ])));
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
            $this->present((string) ($row['s_kinship'] ?? '')) ?: 'sin parentesco',
        ])));
    }

    /**
     * @param  array<string, string>  $row
     */
    private function addressLine(array $row): string
    {
        return trim(implode(' ', array_filter([
            $this->present((string) ($row['street_type'] ?? '')),
            $this->present((string) ($row['street'] ?? '')),
            $this->present((string) ($row['exterior'] ?? '')) !== '' ? 'ext '.$row['exterior'] : 'sin número exterior',
            $this->present((string) ($row['interior'] ?? '')) !== '' ? 'int '.$row['interior'] : '',
            $this->present((string) ($row['settlement_type'] ?? '')),
            $this->present((string) ($row['settlement'] ?? '')),
            $this->present((string) ($row['city'] ?? '')),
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

    private function digits(string $value): ?string
    {
        $digits = preg_replace('/\D+/', '', $value) ?? '';

        return strlen($digits) >= 8 ? $digits : null;
    }
}

<?php

namespace App\Console\Commands\temporal;

use App\Enums\EnrollmentStatus;
use App\Models\AcademicYear;
use App\Models\Address;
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
 * Load 3° primary tutor and address from DIRECTORIO TERCER GRADO.
 * Match is the student's CURP only. Address cells are stored as written.
 * A row is left pending when the primary tutor we would change is already linked to 1° or 2°.
 * Secondary tutors are never written; they are only listed for a manual comparison.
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

        $guardiansByCurp = $this->guardiansByCurp();
        $protectedIds = $this->protectedGuardianIds($year->id, $lowerGradeIds);

        $plans = [];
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
                $review = $this->secondaryComparison(null, $row, (string) ($row['group'] ?? ''), $row['student_name']);
                if ($review !== null) {
                    $secondaryReview[] = $review;
                }

                continue;
            }

            /** @var Enrollment $enrollment */
            $enrollment = $found[0];
            $usedEnrollmentIds[(int) $enrollment->id] = true;
            $student = $enrollment->student;
            $review = $this->secondaryComparison(
                $student,
                $row,
                (string) ($row['group'] ?? $enrollment->classGroup?->name ?? ''),
                $this->personName($student->profile),
            );
            if ($review !== null) {
                $secondaryReview[] = $review;
            }
            $decision = $this->decide($student, $row, $enrollment, $guardiansByCurp, $protectedIds);

            if ($decision['status'] === 'pending') {
                $pending[] = $decision['report'];

                continue;
            }
            if ($decision['status'] === 'no_curp') {
                $missingCurp[] = $decision['report'];
                if (! $write) {
                    continue;
                }

                try {
                    DB::transaction(function () use ($decision) {
                        ($decision['write'])();
                    });
                } catch (Throwable $exception) {
                    $problems[] = [
                        'excel_row' => $row['row'],
                        'student' => $row['student_name'],
                        'curp' => $studentCurp,
                        'reason' => $exception->getMessage(),
                    ];
                }

                continue;
            }
            if ($decision['status'] === 'problem') {
                $problems[] = $decision['report'];

                continue;
            }

            $plans[] = $decision['plan'];
            if (! $write) {
                continue;
            }

            try {
                DB::transaction(function () use ($decision) {
                    ($decision['write'])();
                });
                $applied++;
            } catch (Throwable $exception) {
                $problems[] = [
                    'excel_row' => $row['row'],
                    'student' => $row['student_name'],
                    'curp' => $studentCurp,
                    'reason' => $exception->getMessage(),
                ];
            }
        }

        foreach ($enrollments as $enrollment) {
            if (isset($usedEnrollmentIds[(int) $enrollment->id])) {
                continue;
            }
            $review = $this->secondaryComparison(
                $enrollment->student,
                null,
                (string) ($enrollment->classGroup?->name ?? ''),
                $this->personName($enrollment->student?->profile),
            );
            if ($review !== null) {
                $secondaryReview[] = $review;
            }
        }

        return [
            'dry_run' => ! $write,
            'sheet' => $sheetName,
            'academic_year_label' => trim($year->year_start.'-'.$year->year_end),
            'excel_rows' => count($rows),
            'db_students' => $enrollments->count(),
            'plans' => $plans,
            'pending_lower' => $pending,
            'missing_tutor_curp' => $missingCurp,
            'unmatched' => $unmatched,
            'only_in_db' => $this->onlyInDatabase($enrollments, $usedEnrollmentIds),
            'secondary_review' => $secondaryReview,
            'problems' => $problems,
            'applied' => $write ? $applied : 0,
        ];
    }

    /**
     * @param  array<string, Guardian>  $guardiansByCurp
     * @param  array<int, true>  $protectedIds
     * @param  array<string, string>  $row
     * @return array{status: string, report?: array<string, string>, plan?: array<string, mixed>, write?: callable}
     */
    private function decide(
        Student $student,
        array $row,
        Enrollment $enrollment,
        array $guardiansByCurp,
        array $protectedIds,
    ): array {
        $student->loadMissing('profile.address', 'guardians.profile');
        $studentCurp = Curp::normalize((string) $student->profile?->national_id);
        $primary = $this->resolvePrimary($student, $row, $studentCurp, $guardiansByCurp, $protectedIds);

        $base = [
            'excel_row' => $row['row'],
            'student' => $this->personName($student->profile),
            'curp' => $studentCurp,
            'group' => (string) ($row['group'] ?? ''),
        ];

        if ($primary['status'] === 'no_curp') {
            return [
                'status' => 'no_curp',
                'report' => $base + [
                    'tutor' => $this->excelPrimaryName($row) !== '' ? $this->excelPrimaryName($row) : '—',
                    'phone' => $this->digits((string) ($row['phone'] ?? '')) ?? '—',
                    'kinship' => $this->present((string) ($row['kinship'] ?? '')) ?: '—',
                    'reason' => $primary['reason'],
                ],
                'write' => function () use ($student, $row) {
                    $this->writeAddress($student, $row, []);
                },
            ];
        }

        if ($primary['status'] !== 'ok') {
            return [
                'status' => $primary['status'],
                'report' => $base + ['reason' => $primary['reason']],
            ];
        }

        $excelCurp = $primary['curp'];
        $completeness = $this->excelCompleteness($row, $excelCurp);
        $notes = array_values(array_filter([
            $primary['note'],
            trim((string) ($row['notes'] ?? '')),
        ]));
        $dbGroup = trim((string) ($enrollment->classGroup?->name ?? ''));
        if ($dbGroup !== '' && ! $this->sameGroup((string) $row['group'], $dbGroup)) {
            $notes[] = 'Grupo en base: '.$dbGroup.'. No se cambia el grupo.';
        }

        $target = $primary['guardian'];
        $plan = [
            'excel_row' => $row['row'],
            'student_id' => $student->id,
            'student' => $base['student'],
            'group' => $base['group'] !== '' ? $base['group'] : $dbGroup,
            'mode' => $primary['mode'],
            'before' => $target?->profile ? $this->snapshot($target, $student) : '— sin tutor principal —',
            'after' => $this->excelPrimarySnapshot($row),
            'address' => $this->addressLine($row),
            'completeness' => $completeness['status'],
            'missing' => $completeness['missing'],
            'also_linked' => $target ? $this->otherStudentsLabel($target, (int) $student->id) : '',
            'note' => implode(' | ', $notes),
        ];

        $write = function () use ($student, $row, $primary) {
            $this->applyRow($student, $row, $primary);
        };

        return ['status' => 'apply', 'plan' => $plan, 'write' => $write];
    }

    /**
     * @param  array<string, string>  $row
     * @param  array<string, Guardian>  $guardiansByCurp
     * @param  array<int, true>  $protectedIds
     * @return array{status: string, reason?: string, mode?: string, guardian?: ?Guardian, curp?: ?string, note?: string}
     */
    private function resolvePrimary(
        Student $student,
        array $row,
        string $studentCurp,
        array $guardiansByCurp,
        array $protectedIds,
    ): array {
        $rawCurp = trim((string) ($row['g_curp'] ?? ''));
        $excelCurp = $this->usableTutorCurp($rawCurp, $studentCurp);
        $current = $student->guardians->first(fn (Guardian $guardian) => (bool) ($guardian->pivot->is_primary ?? false));
        $byCurp = $excelCurp !== null ? ($guardiansByCurp[$excelCurp] ?? null) : null;

        if ($byCurp && isset($protectedIds[(int) $byCurp->id])) {
            return [
                'status' => 'pending',
                'reason' => 'La CURP del tutor principal ya pertenece a un tutor de 1° o 2° ('.$this->personName($byCurp->profile).'). No se modifica.',
            ];
        }

        if ($current && isset($protectedIds[(int) $current->id]) && (! $byCurp || (int) $byCurp->id === (int) $current->id)) {
            return [
                'status' => 'pending',
                'reason' => 'El tutor principal actual también es tutor de 1° o 2° ('.$this->personName($current->profile).'). No se modifica.',
            ];
        }

        if ($excelCurp === null) {
            return [
                'status' => 'no_curp',
                'reason' => $rawCurp === ''
                    ? 'Sin CURP de tutor principal. No se agrega.'
                    : 'CURP de tutor inválida o igual a la del alumno ('.$rawCurp.'). No se agrega.',
            ];
        }

        if ($byCurp) {
            $same = $current && (int) $current->id === (int) $byCurp->id;

            return [
                'status' => 'ok',
                'mode' => $same ? 'actualizar' : 'enlazar',
                'guardian' => $byCurp,
                'curp' => $excelCurp,
                'note' => '',
            ];
        }

        if (! $current) {
            return [
                'status' => 'ok',
                'mode' => 'crear',
                'guardian' => null,
                'curp' => $excelCurp,
                'note' => '',
            ];
        }

        return [
            'status' => 'ok',
            'mode' => 'actualizar',
            'guardian' => $current,
            'curp' => $excelCurp,
            'note' => '',
        ];
    }

    /**
     * Read-only comparison. Null when neither side has a secondary tutor.
     *
     * @param  array<string, string>|null  $row
     * @return array{excel_row: string, group: string, student: string, db_secondary: string, excel_secondary: string, situation: string}|null
     */
    private function secondaryComparison(?Student $student, ?array $row, string $group, string $studentName): ?array
    {
        $db = $student ? $this->dbSecondaryLabel($student) : '';
        $excel = $row !== null && $this->hasSecondary($row) ? $this->excelSecondarySnapshot($row) : '';
        if ($db === '' && $excel === '') {
            return null;
        }

        $enrolled = $student !== null;
        $situation = match (true) {
            ! $enrolled => 'no está en 3°',
            $db !== '' && $excel !== '' => 'ya tiene',
            $db !== '' => 'ya tiene, el Excel no trae',
            default => 'no tiene',
        };

        return [
            'excel_row' => $row['row'] ?? '—',
            'group' => $group,
            'student' => $studentName,
            'db_secondary' => $db !== '' ? $db : ($enrolled ? 'no tiene' : 'no inscrito en 3°'),
            'excel_secondary' => $excel !== '' ? $excel : 'no viene en el Excel',
            'situation' => $situation,
        ];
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

    /**
     * @param  array<string, string>  $row
     * @param  array{mode: string, guardian: ?Guardian, curp: ?string}  $primary
     */
    private function applyRow(Student $student, array $row, array $primary): void
    {
        $student->loadMissing('profile', 'guardians');
        $kinship = $this->present((string) ($row['kinship'] ?? ''));
        $phone = $this->digits((string) ($row['phone'] ?? ''));
        $target = $primary['guardian'];
        if ($primary['curp'] === null || $primary['curp'] === '') {
            throw new RuntimeException('No se agrega un tutor principal sin CURP.');
        }

        if ($primary['mode'] === 'crear' || ! $target?->profile) {
            $curp = $primary['curp'];
            $derived = Curp::derive($curp);
            $profile = Profile::query()->create([
                'first_name' => $this->present((string) $row['g_name']) ?: 'NO_ESPECIFICADO',
                'last_name' => $this->present((string) $row['g_paterno']) ?: 'NO_ESPECIFICADO',
                'second_last_name' => $this->present((string) $row['g_materno']) ?: null,
                'national_id' => $curp,
                'phone_number' => $phone,
                'gender' => $derived['gender'] ?? 'O',
                'birth_date' => $derived['birth_date'] ?? null,
            ]);
            $target = Guardian::query()->create([
                'profile_id' => $profile->id,
                'Kinship' => $kinship !== '' ? $kinship : null,
            ]);
        } else {
            $this->fillProfile(
                $target->profile,
                (string) $row['g_name'],
                (string) $row['g_paterno'],
                (string) $row['g_materno'],
                $phone,
                $primary['curp'],
            );
            if ($kinship !== '') {
                $target->update(['Kinship' => $kinship]);
            }
        }

        $this->linkRole($student, $target, primary: true, kinship: $kinship !== '' ? $kinship : null);

        if ($target->profile) {
            $this->writeAddress($student, $row, [$target->profile]);
        }
        $this->roles->normalizeRoles((int) $student->id);
    }

    private function fillProfile(
        Profile $profile,
        string $first,
        string $paterno,
        string $materno,
        ?string $phone,
        ?string $curp,
    ): void {
        $first = $this->present($first);
        $paterno = $this->present($paterno);
        $materno = $this->present($materno);
        if ($first !== '') {
            $profile->first_name = $first;
        }
        if ($paterno !== '') {
            $profile->last_name = $paterno;
        } elseif (trim((string) $profile->last_name) === '') {
            $profile->last_name = 'NO_ESPECIFICADO';
        }
        $profile->second_last_name = $materno !== '' ? $materno : null;
        if ($phone !== null) {
            $profile->phone_number = $phone;
        }
        if ($curp !== null && Curp::normalize((string) $profile->national_id) !== $curp) {
            $taken = Profile::query()->where('national_id', $curp)->whereKeyNot($profile->id)->exists();
            if ($taken) {
                throw new RuntimeException('La CURP '.$curp.' ya pertenece a otro perfil.');
            }
            $profile->national_id = $curp;
            $derived = Curp::derive($curp);
            if ($derived !== null) {
                $profile->birth_date = $derived['birth_date'];
                $profile->gender = $derived['gender'];
            }
        }
        $profile->save();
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

    /**
     * @param  array<string, string>  $row
     * @param  list<Profile>  $guardianProfiles
     */
    private function writeAddress(Student $student, array $row, array $guardianProfiles): void
    {
        $student->loadMissing('profile');
        $profile = $student->profile;
        if (! $profile) {
            return;
        }

        $current = $profile->address_id ? Address::query()->find($profile->address_id) : null;
        $keepIds = array_merge(
            [$profile->id],
            array_map(fn (Profile $item) => (int) $item->id, $guardianProfiles),
        );
        $shared = $current && Profile::query()
            ->where('address_id', $current->id)
            ->whereNotIn('id', $keepIds)
            ->exists();

        if ($current && ! $shared) {
            $current->update($this->addressPayload($row, creating: false));
            $address = $current;
        } else {
            $address = Address::query()->create($this->addressPayload($row, creating: true));
            $profile->address_id = $address->id;
            $profile->save();
        }

        foreach ($guardianProfiles as $guardianProfile) {
            $guardianProfile->address_id = $address->id;
            $guardianProfile->save();
        }
    }

    /**
     * @param  array<string, string>  $row
     * @return array<string, string|null>
     */
    private function addressPayload(array $row, bool $creating): array
    {
        $payload = [
            'street_type' => $this->present((string) ($row['street_type'] ?? '')) ?: 'CALLE',
            'street_name' => $this->present((string) ($row['street'] ?? '')) ?: 'NO_ESPECIFICADO',
            'house_number' => $this->present((string) ($row['exterior'] ?? '')) ?: 'SN',
            'unit_number' => $this->present((string) ($row['interior'] ?? '')) ?: null,
            'neighborhood_type' => $this->present((string) ($row['settlement_type'] ?? '')) ?: 'COLONIA',
            'neighborhood_name' => $this->present((string) ($row['settlement'] ?? '')) ?: 'NO_ESPECIFICADO',
            'city' => $this->present((string) ($row['city'] ?? '')) ?: 'NO_ESPECIFICADO',
        ];
        if ($creating) {
            $payload['postal_code'] = '00000';
            $payload['state'] = 'Oaxaca';
        }

        return $payload;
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
     * @return array<string, Guardian>
     */
    private function guardiansByCurp(): array
    {
        $indexed = [];
        $guardians = Guardian::query()->with('profile')->get();
        foreach ($guardians as $guardian) {
            $curp = Curp::normalize((string) $guardian->profile?->national_id);
            if ($curp === '' || str_starts_with($curp, 'NO_ESPECIFICADO') || str_starts_with($curp, 'TUT')) {
                continue;
            }
            $indexed[$curp] = $guardian;
        }

        return $indexed;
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
     * @return array{status: 'completo'|'parcial', missing: list<string>}
     */
    private function excelCompleteness(array $row, ?string $excelCurp): array
    {
        $checks = [
            'nombre tutor' => $this->present((string) ($row['g_name'] ?? '')) !== '',
            'apellido paterno' => $this->present((string) ($row['g_paterno'] ?? '')) !== '',
            'apellido materno' => $this->present((string) ($row['g_materno'] ?? '')) !== '',
            'CURP tutor' => $excelCurp !== null,
            'teléfono' => $this->digits((string) ($row['phone'] ?? '')) !== null,
            'parentesco' => $this->present((string) ($row['kinship'] ?? '')) !== '',
            'tipo de vialidad' => $this->present((string) ($row['street_type'] ?? '')) !== '',
            'calle' => $this->present((string) ($row['street'] ?? '')) !== '',
            'número exterior' => $this->present((string) ($row['exterior'] ?? '')) !== '',
            'tipo de asentamiento' => $this->present((string) ($row['settlement_type'] ?? '')) !== '',
            'colonia' => $this->present((string) ($row['settlement'] ?? '')) !== '',
            'municipio' => $this->present((string) ($row['city'] ?? '')) !== '',
        ];

        $missing = [];
        foreach ($checks as $label => $ok) {
            if (! $ok) {
                $missing[] = $label;
            }
        }

        return [
            'status' => $missing === [] ? 'completo' : 'parcial',
            'missing' => $missing,
        ];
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

    private function otherStudentsLabel(Guardian $guardian, int $exceptStudentId): string
    {
        $guardian->loadMissing('students.profile');
        $names = $guardian->students
            ->filter(fn (Student $student) => (int) $student->id !== $exceptStudentId)
            ->map(fn (Student $student) => $this->personName($student->profile))
            ->filter()
            ->values();

        return $names->isEmpty() ? '' : $names->implode(', ');
    }

    private function personName(?Profile $profile): string
    {
        if (! $profile) {
            return '';
        }

        return trim($profile->first_name.' '.$profile->last_name.' '.($profile->second_last_name ?? ''));
    }

    private function sameGroup(string $excel, string $db): bool
    {
        $normalize = fn (string $value) => preg_replace('/[^A-Z0-9]/', '', $this->headerKey($value)) ?? '';

        return $normalize($excel) !== '' && $normalize($excel) === $normalize($db);
    }

    private function digits(string $value): ?string
    {
        $digits = preg_replace('/\D+/', '', $value) ?? '';

        return strlen($digits) >= 8 ? $digits : null;
    }
}

<?php

namespace App\Services\Schedules;

use App\Exceptions\ScheduleImportBlockedException;
use App\Models\AcademicYear;
use App\Models\Schedule;
use App\Models\Subject;
use App\Models\Teacher;
use App\Models\User;
use App\Models\Workshop;
use App\Notifications\ScheduleImportCompletedNotification;
use App\Services\NotificationDispatchService;
use App\Services\Schedules\Excel\GroupScheduleParser;
use App\Services\Schedules\Excel\ScheduleWorkbookReader;
use App\Services\Schedules\Excel\SubjectMatcher;
use App\Services\Schedules\Excel\TeacherMatcher;
use App\Services\Schedules\Excel\TeacherScheduleParser;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Spatie\Permission\Exceptions\PermissionDoesNotExist;

class ScheduleImportService
{
    public function __construct(
        private readonly NotificationDispatchService $notifications,
        private readonly ScheduleConflictDetector $conflicts,
    ) {}

    /**
     * @param  array<string, int|null>  $subjectMap
     * @param  array<string, int|null>  $teacherMap
     */
    public function import(
        int $academicYearId,
        string $gruposPath,
        ?string $docentesPath = null,
        bool $dryRun = true,
        ?User $importedBy = null,
        array $subjectMap = [],
        array $teacherMap = [],
    ): ScheduleImportSummary {
        $year = AcademicYear::findOrFail($academicYearId);
        $tecnologia = Subject::query()->where('code', 'TECNOLOGIA')->first();
        if (! $tecnologia) {
            throw new RuntimeException('Falta la materia Tecnología (code=TECNOLOGIA).');
        }

        $reader = new ScheduleWorkbookReader;
        $subjects = new SubjectMatcher(Subject::all(), $tecnologia, $reader, $subjectMap);
        $teachers = new TeacherMatcher($teacherMap);
        $workshops = Workshop::query()->where('is_active', true)->get();
        $groupParser = new GroupScheduleParser($reader, $subjects, $tecnologia);
        $teacherParser = new TeacherScheduleParser($reader, $teachers, $tecnologia, $workshops);

        $run = function () use (
            $gruposPath,
            $docentesPath,
            $year,
            $groupParser,
            $teacherParser,
            $subjects,
            $teachers,
            $dryRun,
        ): ScheduleImportSummary {
            $planned = [];

            if (is_file($gruposPath)) {
                $planned = array_merge($planned, $groupParser->parse($gruposPath, $year));
            }

            if ($docentesPath && is_file($docentesPath)) {
                $planned = array_merge($planned, $teacherParser->parseWorkshops($docentesPath, $year));
            }

            $conflicts = $this->conflicts->detect($planned, $year);
            $canApply = ! $subjects->hasUnresolved() && ! $teachers->hasUnresolved() && $conflicts === [];

            if (! $dryRun && ! $canApply) {
                throw new ScheduleImportBlockedException(
                    $this->makeSummary(
                        dryRun: false,
                        planned: $planned,
                        created: 0,
                        skipped: 0,
                        teacherParser: $teacherParser,
                        subjects: $subjects,
                        teachers: $teachers,
                        conflicts: $conflicts,
                        canApply: false,
                    )
                );
            }

            $created = 0;
            $skipped = 0;
            foreach ($planned as $row) {
                $result = $this->upsertRow($row, $dryRun);
                if ($result === 'created') {
                    $created++;
                } else {
                    $skipped++;
                }
            }

            if ($docentesPath && is_file($docentesPath)) {
                $teacherParser->assignRegularTeachers($docentesPath, $year);
            }

            return $this->makeSummary(
                dryRun: $dryRun,
                planned: $planned,
                created: $dryRun ? 0 : $created,
                skipped: $skipped,
                teacherParser: $teacherParser,
                subjects: $subjects,
                teachers: $teachers,
                conflicts: $conflicts,
                canApply: $canApply,
            );
        };

        if ($dryRun) {
            $summary = null;
            try {
                DB::transaction(function () use ($run, &$summary): void {
                    $summary = $run();
                    throw new RuntimeException('__DRY_RUN_ROLLBACK__');
                });
            } catch (RuntimeException $e) {
                if ($e->getMessage() !== '__DRY_RUN_ROLLBACK__') {
                    throw $e;
                }
            }

            return $summary ?? $this->emptySummary();
        }

        $summary = DB::transaction($run);
        try {
            $this->notifications->notifyUsersWithPermission(
                'import schedules',
                new ScheduleImportCompletedNotification($year, $summary),
                $importedBy,
            );
        } catch (PermissionDoesNotExist) {
            // El seeder aún no corrió en este entorno.
        }

        return $summary;
    }

    /**
     * @param  array<string, mixed>  $row
     */
    private function upsertRow(array $row, bool $dryRun): string
    {
        $query = Schedule::query()
            ->where('school_class_id', $row['school_class_id'])
            ->where('day', $row['day'])
            ->where('start_time', $row['start_time']);
        if (($row['workshop_id'] ?? null) === null) {
            $query->whereNull('workshop_id');
        } else {
            $query->where('workshop_id', $row['workshop_id']);
        }

        $existing = $query->first();
        if ($existing) {
            // Nunca borrar. Si ya hay asistencia, no se toca la identidad del slot.
            if ($existing->attendances()->exists()) {
                return 'skipped';
            }
            if (! $dryRun && empty($existing->teacher_id) && ! empty($row['teacher_id'])) {
                $existing->teacher_id = $row['teacher_id'];
                $existing->save();
            }

            return 'skipped';
        }

        if ($dryRun) {
            return 'created';
        }

        try {
            Schedule::create($row);
        } catch (UniqueConstraintViolationException) {
            return 'skipped';
        }

        return 'created';
    }

    /**
     * @param  list<array<string, mixed>>  $planned
     * @param  list<array{type: string, day: string, start_time: string, end_time: string, label: string}>  $conflicts
     */
    private function makeSummary(
        bool $dryRun,
        array $planned,
        int $created,
        int $skipped,
        TeacherScheduleParser $teacherParser,
        SubjectMatcher $subjects,
        TeacherMatcher $teachers,
        array $conflicts,
        bool $canApply,
    ): ScheduleImportSummary {
        return new ScheduleImportSummary(
            dryRun: $dryRun,
            planned: count($planned),
            created: $created,
            skipped: $skipped,
            preview: array_slice($planned, 0, 40),
            workshopSheets: $teacherParser->workshopSheets(),
            unmatchedSubjects: $subjects->unmatched(),
            unmatchedTeachers: $teachers->unmatched(),
            teachersAssigned: $teacherParser->teachersAssigned(),
            canApply: $canApply,
            conflicts: $conflicts,
            subjects: $subjects->resolution(),
            teachers: $teachers->resolution(),
            workshops: [
                'matched' => $teacherParser->workshopMatches(),
                'unmatched' => [],
            ],
            catalog: $this->catalog(),
        );
    }

    private function emptySummary(): ScheduleImportSummary
    {
        return new ScheduleImportSummary(
            dryRun: true,
            planned: 0,
            created: 0,
            skipped: 0,
            preview: [],
            workshopSheets: [],
            unmatchedSubjects: [],
            unmatchedTeachers: [],
            teachersAssigned: 0,
            canApply: false,
            catalog: $this->catalog(),
        );
    }

    /**
     * @return array{subjects: list<array{id: int, name: string}>, teachers: list<array{id: int, name: string}>}
     */
    private function catalog(): array
    {
        return [
            'subjects' => Subject::query()
                ->orderBy('name')
                ->get(['id', 'name'])
                ->map(fn (Subject $subject) => ['id' => $subject->id, 'name' => $subject->name])
                ->all(),
            'teachers' => Teacher::query()
                ->with('profile')
                ->orderBy('id')
                ->get()
                ->map(fn (Teacher $teacher) => [
                    'id' => $teacher->id,
                    'name' => $teacher->profile?->fullName() ?: 'Docente #'.$teacher->id,
                ])
                ->all(),
        ];
    }
}

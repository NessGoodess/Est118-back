<?php

namespace App\Services\Schedules;

use App\Models\AcademicYear;
use App\Models\Schedule;
use App\Models\SchoolClass;
use App\Models\Subject;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class ScheduleManualService
{
    public function __construct(
        private readonly ScheduleConflictDetector $conflicts,
    ) {}

    /**
     * @param  array<string, mixed>  $data
     */
    public function create(array $data): Schedule
    {
        $yearId = (int) ($data['academic_year_id'] ?? 0);
        if ($yearId <= 0) {
            throw ValidationException::withMessages(['academic_year_id' => 'Ciclo escolar requerido.']);
        }

        return DB::transaction(function () use ($data, $yearId) {
            $schoolClass = $this->resolveSchoolClass($data);
            $row = $this->normalizeRow(array_merge($data, [
                'school_class_id' => $schoolClass->id,
            ]));

            if (($row['schedule_type'] ?? 'regular') === 'regular'
                && ! empty($row['teacher_id'])
                && $schoolClass->teacher_id === null) {
                $schoolClass->teacher_id = $row['teacher_id'];
                $schoolClass->save();
            }

            $this->assertNoConflicts([$row], $yearId);

            return Schedule::query()->create($row);
        });
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function update(Schedule $schedule, array $data): Schedule
    {
        if ($schedule->attendances()->exists() && $this->touchesIdentity($schedule, $data)) {
            throw ValidationException::withMessages([
                'schedule' => 'Este bloque ya tiene asistencia; no se puede cambiar día/hora/materia/taller.',
            ]);
        }

        $yearId = (int) ($data['academic_year_id']
            ?? $schedule->schoolClass?->classGroup?->academic_year_id);
        if ($yearId <= 0) {
            throw ValidationException::withMessages(['academic_year_id' => 'Ciclo escolar requerido.']);
        }

        $merged = [
            'school_class_id' => $schedule->school_class_id,
            'workshop_id' => array_key_exists('workshop_id', $data) ? $data['workshop_id'] : $schedule->workshop_id,
            'classroom_id' => array_key_exists('classroom_id', $data) ? $data['classroom_id'] : $schedule->classroom_id,
            'teacher_id' => array_key_exists('teacher_id', $data) ? $data['teacher_id'] : $schedule->teacher_id,
            'day' => $data['day'] ?? $schedule->day,
            'start_time' => $data['start_time'] ?? $schedule->start_time,
            'end_time' => $data['end_time'] ?? $schedule->end_time,
            'schedule_type' => $data['schedule_type'] ?? $schedule->schedule_type,
            'status' => $data['status'] ?? $schedule->status,
        ];

        if (! empty($data['subject_id']) || ! empty($data['class_group_id']) || ! empty($data['school_class_id'])) {
            $schoolClass = $this->resolveSchoolClass(array_merge($data, [
                'class_group_id' => $data['class_group_id'] ?? $schedule->schoolClass?->class_group_id,
                'subject_id' => $data['subject_id'] ?? $schedule->schoolClass?->subject_id,
                'school_class_id' => $data['school_class_id'] ?? null,
            ]));
            $merged['school_class_id'] = $schoolClass->id;
        }

        $row = $this->normalizeRow($merged);
        $this->assertNoConflicts([$row], $yearId, $schedule->id);

        $schedule->fill($row);
        $schedule->save();

        return $schedule->fresh([
            'schoolClass.subject',
            'schoolClass.classGroup.gradeLevel',
            'teacher.profile',
            'workshop',
            'classroom',
        ]);
    }

    public function delete(Schedule $schedule): void
    {
        if ($schedule->attendances()->exists()) {
            throw ValidationException::withMessages([
                'schedule' => 'No se puede eliminar: hay asistencia ligada. Déjalo como borrador o conserva el slot.',
            ]);
        }

        $schedule->delete();
    }

    public function publish(int $academicYearId, ?int $classGroupId = null, ?int $teacherId = null): int
    {
        AcademicYear::query()->findOrFail($academicYearId);

        return Schedule::query()
            ->where('status', 'draft')
            ->when($teacherId !== null, fn ($q) => $q->where('teacher_id', $teacherId))
            ->whereHas(
                'schoolClass.classGroup',
                function ($q) use ($academicYearId, $classGroupId) {
                    $q->where('academic_year_id', $academicYearId);
                    if ($classGroupId) {
                        $q->where('id', $classGroupId);
                    }
                }
            )
            ->update(['status' => 'published']);
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function normalizeRow(array $data): array
    {
        $type = ($data['schedule_type'] ?? 'regular') === 'workshop' ? 'workshop' : 'regular';
        $start = $this->normalizeTime((string) ($data['start_time'] ?? ''));
        $end = $this->normalizeTime((string) ($data['end_time'] ?? ''));
        if ($start === '' || $end === '' || $start >= $end) {
            throw ValidationException::withMessages([
                'start_time' => 'La hora de inicio debe ser anterior a la de fin.',
            ]);
        }

        $day = (string) ($data['day'] ?? '');
        if ($day === '') {
            throw ValidationException::withMessages(['day' => 'El día es obligatorio.']);
        }

        $workshopId = $type === 'workshop' ? ($data['workshop_id'] ?? null) : null;
        if ($type === 'workshop' && empty($workshopId)) {
            throw ValidationException::withMessages([
                'workshop_id' => 'El taller es obligatorio para bloques de taller.',
            ]);
        }

        $schoolClassId = (int) ($data['school_class_id'] ?? 0);
        if ($schoolClassId <= 0) {
            throw ValidationException::withMessages([
                'school_class_id' => 'Falta la clase (materia + grupo).',
            ]);
        }

        return [
            'school_class_id' => $schoolClassId,
            'workshop_id' => $workshopId ? (int) $workshopId : null,
            'classroom_id' => ! empty($data['classroom_id']) ? (int) $data['classroom_id'] : null,
            'teacher_id' => ! empty($data['teacher_id']) ? (int) $data['teacher_id'] : null,
            'day' => $day,
            'start_time' => $start,
            'end_time' => $end,
            'schedule_type' => $type,
            'status' => ($data['status'] ?? 'draft') === 'published' ? 'published' : 'draft',
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function resolveSchoolClass(array $data): SchoolClass
    {
        if (! empty($data['school_class_id'])) {
            return SchoolClass::query()->findOrFail((int) $data['school_class_id']);
        }

        $groupId = (int) ($data['class_group_id'] ?? 0);
        $subjectId = (int) ($data['subject_id'] ?? 0);
        if ($groupId <= 0 || $subjectId <= 0) {
            throw ValidationException::withMessages([
                'subject_id' => 'Indica materia y grupo (o school_class_id).',
            ]);
        }

        Subject::query()->findOrFail($subjectId);

        return SchoolClass::query()->firstOrCreate(
            [
                'subject_id' => $subjectId,
                'class_group_id' => $groupId,
            ],
            ['teacher_id' => $data['teacher_id'] ?? null]
        );
    }

    /**
     * @param  list<array<string, mixed>>  $planned
     */
    private function assertNoConflicts(array $planned, int $yearId, ?int $ignoreScheduleId = null): void
    {
        $year = AcademicYear::query()->findOrFail($yearId);
        $conflicts = $this->conflicts->detect($planned, $year, $ignoreScheduleId);
        if ($conflicts === []) {
            return;
        }

        throw ValidationException::withMessages([
            'conflicts' => array_map(fn ($c) => $c['label'], $conflicts),
        ]);
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function touchesIdentity(Schedule $schedule, array $data): bool
    {
        if (isset($data['day']) && (string) $data['day'] !== (string) $schedule->day) {
            return true;
        }
        if (isset($data['start_time'])
            && $this->normalizeTime((string) $data['start_time']) !== $this->normalizeTime((string) $schedule->start_time)) {
            return true;
        }
        if (isset($data['end_time'])
            && $this->normalizeTime((string) $data['end_time']) !== $this->normalizeTime((string) $schedule->end_time)) {
            return true;
        }
        if (isset($data['schedule_type']) && (string) $data['schedule_type'] !== (string) $schedule->schedule_type) {
            return true;
        }
        if (array_key_exists('workshop_id', $data)
            && (int) ($data['workshop_id'] ?? 0) !== (int) ($schedule->workshop_id ?? 0)) {
            return true;
        }
        if (isset($data['school_class_id']) && (int) $data['school_class_id'] !== (int) $schedule->school_class_id) {
            return true;
        }
        if (isset($data['subject_id']) && (int) $data['subject_id'] !== (int) ($schedule->schoolClass?->subject_id ?? 0)) {
            return true;
        }
        if (isset($data['class_group_id']) && (int) $data['class_group_id'] !== (int) ($schedule->schoolClass?->class_group_id ?? 0)) {
            return true;
        }

        return false;
    }

    private function normalizeTime(string $time): string
    {
        if (preg_match('/^(\d{2}):(\d{2})(?::(\d{2}))?$/', $time, $m)) {
            return sprintf('%02d:%02d:00', (int) $m[1], (int) $m[2]);
        }
        if (preg_match('/^(\d{1,2}):(\d{2})$/', $time, $m)) {
            return sprintf('%02d:%02d:00', (int) $m[1], (int) $m[2]);
        }

        return $time;
    }
}

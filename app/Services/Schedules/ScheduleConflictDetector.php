<?php

namespace App\Services\Schedules;

use App\Models\AcademicYear;
use App\Models\Schedule;
use App\Models\SchoolClass;

class ScheduleConflictDetector
{
    /**
     * @param  list<array<string, mixed>>  $planned
     * @return list<array{type: string, day: string, start_time: string, end_time: string, label: string}>
     */
    public function detect(array $planned, AcademicYear $year, ?int $ignoreScheduleId = null): array
    {
        $classIds = collect($planned)->pluck('school_class_id')->filter()->unique()->all();
        $classes = SchoolClass::query()
            ->with(['subject:id,name', 'classGroup.gradeLevel', 'teacher.profile'])
            ->whereIn('id', $classIds)
            ->get()
            ->keyBy('id');

        $conflicts = [];
        $seen = [];

        $n = count($planned);
        for ($i = 0; $i < $n; $i++) {
            for ($j = $i + 1; $j < $n; $j++) {
                $conflict = $this->pairConflict($planned[$i], $planned[$j], $classes);
                if ($conflict !== null) {
                    $key = $conflict['type'].'|'.$conflict['label'].'|'.$conflict['day'].'|'.$conflict['start_time'];
                    if (! isset($seen[$key])) {
                        $seen[$key] = true;
                        $conflicts[] = $conflict;
                    }
                }
            }
        }

        $existing = Schedule::query()
            ->with(['schoolClass.subject:id,name', 'schoolClass.classGroup.gradeLevel', 'teacher.profile'])
            ->whereHas('schoolClass.classGroup', fn ($query) => $query->where('academic_year_id', $year->id))
            ->when($ignoreScheduleId, fn ($query) => $query->where('id', '!=', $ignoreScheduleId))
            ->get();

        foreach ($planned as $row) {
            foreach ($existing as $schedule) {
                if ($this->sameSlot($row, $schedule)) {
                    continue;
                }
                $asRow = [
                    'school_class_id' => $schedule->school_class_id,
                    'workshop_id' => $schedule->workshop_id,
                    'classroom_id' => $schedule->classroom_id,
                    'teacher_id' => $schedule->teacher_id,
                    'day' => $schedule->day,
                    'start_time' => $this->normalizeTime((string) $schedule->start_time),
                    'end_time' => $this->normalizeTime((string) $schedule->end_time),
                ];
                $existingClass = $schedule->schoolClass;
                if ($existingClass && ! $classes->has($existingClass->id)) {
                    $classes->put($existingClass->id, $existingClass);
                }
                $conflict = $this->pairConflict($row, $asRow, $classes);
                if ($conflict !== null) {
                    $conflict['label'] = 'Existente · '.$conflict['label'];
                    $key = $conflict['type'].'|'.$conflict['label'].'|'.$conflict['day'].'|'.$conflict['start_time'];
                    if (! isset($seen[$key])) {
                        $seen[$key] = true;
                        $conflicts[] = $conflict;
                    }
                }
            }
        }

        return $conflicts;
    }

    /**
     * @param  array<string, mixed>  $left
     * @param  array<string, mixed>  $right
     * @param  \Illuminate\Support\Collection<int, SchoolClass>  $classes
     * @return array{type: string, day: string, start_time: string, end_time: string, label: string}|null
     */
    private function pairConflict(array $left, array $right, $classes): ?array
    {
        if (($left['day'] ?? null) !== ($right['day'] ?? null)) {
            return null;
        }
        if (! $this->overlaps(
            (string) ($left['start_time'] ?? ''),
            (string) ($left['end_time'] ?? ''),
            (string) ($right['start_time'] ?? ''),
            (string) ($right['end_time'] ?? ''),
        )) {
            return null;
        }
        if ($this->sameIdentity($left, $right)) {
            return null;
        }

        $leftClass = $classes->get($left['school_class_id'] ?? null);
        $rightClass = $classes->get($right['school_class_id'] ?? null);
        $day = (string) $left['day'];
        $start = (string) $left['start_time'];
        $end = (string) $left['end_time'];

        $leftGroupId = $leftClass?->class_group_id;
        $rightGroupId = $rightClass?->class_group_id;
        if ($leftGroupId && $leftGroupId === $rightGroupId && ! $this->isGroupDesdoble($left, $right)) {
            return [
                'type' => 'group',
                'day' => $day,
                'start_time' => $start,
                'end_time' => $end,
                'label' => $this->groupLabel($leftClass).': '.$this->subjectLabel($leftClass).' y '.$this->subjectLabel($rightClass),
            ];
        }

        $leftTeacher = $left['teacher_id'] ?? $leftClass?->teacher_id;
        $rightTeacher = $right['teacher_id'] ?? $rightClass?->teacher_id;
        if ($leftTeacher && (int) $leftTeacher === (int) $rightTeacher && ! $this->isTeacherWorkshopDesdoble($left, $right)) {
            return [
                'type' => 'teacher',
                'day' => $day,
                'start_time' => $start,
                'end_time' => $end,
                'label' => $this->teacherLabel($leftClass, $leftTeacher).' · '.$this->groupLabel($leftClass).' y '.$this->groupLabel($rightClass),
            ];
        }

        $leftRoom = $left['classroom_id'] ?? null;
        $rightRoom = $right['classroom_id'] ?? null;
        if (
            $leftRoom
            && (int) $leftRoom === (int) $rightRoom
            && ! $this->hasWorkshop($left)
            && ! $this->hasWorkshop($right)
        ) {
            return [
                'type' => 'classroom',
                'day' => $day,
                'start_time' => $start,
                'end_time' => $end,
                'label' => 'Aula #'.$leftRoom.' · '.$this->groupLabel($leftClass).' y '.$this->groupLabel($rightClass),
            ];
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $left
     * @param  array<string, mixed>  $right
     */
    private function sameIdentity(array $left, array $right): bool
    {
        return (int) ($left['school_class_id'] ?? 0) === (int) ($right['school_class_id'] ?? 0)
            && (int) ($left['workshop_id'] ?? 0) === (int) ($right['workshop_id'] ?? 0)
            && (string) ($left['day'] ?? '') === (string) ($right['day'] ?? '')
            && (string) ($left['start_time'] ?? '') === (string) ($right['start_time'] ?? '');
    }

    private function sameSlot(array $row, Schedule $schedule): bool
    {
        $workshopMatch = $row['workshop_id'] === null
            ? $schedule->workshop_id === null
            : (int) $schedule->workshop_id === (int) $row['workshop_id'];

        return (int) $schedule->school_class_id === (int) $row['school_class_id']
            && $workshopMatch
            && $schedule->day === $row['day']
            && $this->normalizeTime((string) $schedule->start_time) === (string) $row['start_time'];
    }

    /**
     * @param  array<string, mixed>  $left
     * @param  array<string, mixed>  $right
     */
    private function isGroupDesdoble(array $left, array $right): bool
    {
        return $this->hasWorkshop($left) && $this->hasWorkshop($right);
    }

    /**
     * @param  array<string, mixed>  $left
     * @param  array<string, mixed>  $right
     */
    private function isTeacherWorkshopDesdoble(array $left, array $right): bool
    {
        return $this->hasWorkshop($left) && $this->hasWorkshop($right);
    }

    /**
     * @param  array<string, mixed>  $row
     */
    private function hasWorkshop(array $row): bool
    {
        return ($row['workshop_id'] ?? null) !== null;
    }

    private function overlaps(string $aStart, string $aEnd, string $bStart, string $bEnd): bool
    {
        if ($aStart === '' || $aEnd === '' || $bStart === '' || $bEnd === '') {
            return false;
        }

        return $aStart < $bEnd && $bStart < $aEnd;
    }

    private function groupLabel(?SchoolClass $class): string
    {
        if (! $class?->classGroup) {
            return 'Grupo';
        }
        $grade = $class->classGroup->gradeLevel?->name ?? '';
        $letter = $class->classGroup->name ?? '';

        return trim($grade.' '.$letter) ?: 'Grupo';
    }

    private function subjectLabel(?SchoolClass $class): string
    {
        return $class?->subject?->name ?? 'Materia';
    }

    private function teacherLabel(?SchoolClass $class, mixed $teacherId): string
    {
        $name = $class?->teacher?->profile?->fullName();
        if (is_string($name) && $name !== '') {
            return $name;
        }

        return 'Docente #'.(int) $teacherId;
    }

    private function normalizeTime(string $time): string
    {
        if (preg_match('/^(\d{2}:\d{2}:\d{2})/', $time, $m)) {
            return $m[1];
        }
        if (preg_match('/^(\d{1,2}:\d{2})/', $time, $m)) {
            [$h, $min] = explode(':', $m[1]);

            return sprintf('%02d:%02d:00', (int) $h, (int) $min);
        }

        return $time;
    }
}

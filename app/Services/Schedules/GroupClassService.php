<?php

namespace App\Services\Schedules;

use App\Models\ClassGroup;
use App\Models\Schedule;
use App\Models\SchoolClass;
use App\Models\Subject;
use App\Models\Teacher;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class GroupClassService
{
    /**
     * Materias (school_classes) del grupo.
     *
     * @return Collection<int, SchoolClass>
     */
    public function forGroup(ClassGroup $group): Collection
    {
        return SchoolClass::query()
            ->with(['subject', 'teacher.profile', 'classGroup.gradeLevel'])
            ->where('class_group_id', $group->id)
            ->orderBy('id')
            ->get();
    }

    /**
     * Reemplaza el set de materias del grupo.
     * Cada ítem: subject_id + teacher_id opcional.
     * No elimina school_class si ya tiene horarios.
     *
     * @param  list<array{subject_id: int, teacher_id?: int|null}>  $rows
     * @return Collection<int, SchoolClass>
     */
    public function sync(ClassGroup $group, array $rows): Collection
    {
        $normalized = collect($rows)
            ->map(fn (array $row) => [
                'subject_id' => (int) ($row['subject_id'] ?? 0),
                'teacher_id' => array_key_exists('teacher_id', $row) && $row['teacher_id'] !== null && $row['teacher_id'] !== ''
                    ? (int) $row['teacher_id']
                    : null,
            ])
            ->filter(fn (array $row) => $row['subject_id'] > 0)
            ->unique('subject_id')
            ->values();

        $subjectIds = $normalized->pluck('subject_id');
        $validSubjects = Subject::query()->whereIn('id', $subjectIds)->pluck('id');
        $missingSubjects = $subjectIds->diff($validSubjects);
        if ($missingSubjects->isNotEmpty()) {
            throw ValidationException::withMessages([
                'classes' => 'Hay materias que no existen en el catálogo.',
            ]);
        }

        $teacherIds = $normalized->pluck('teacher_id')->filter()->unique()->values();
        if ($teacherIds->isNotEmpty()) {
            $validTeachers = Teacher::query()->whereIn('id', $teacherIds)->pluck('id');
            $missingTeachers = $teacherIds->diff($validTeachers);
            if ($missingTeachers->isNotEmpty()) {
                throw ValidationException::withMessages([
                    'classes' => 'Hay docentes que no existen.',
                ]);
            }
        }

        return DB::transaction(function () use ($group, $normalized) {
            $existing = SchoolClass::query()
                ->where('class_group_id', $group->id)
                ->get()
                ->keyBy('subject_id');

            $keptIds = [];

            foreach ($normalized as $row) {
                $schoolClass = $existing->get($row['subject_id']);
                if ($schoolClass === null) {
                    $schoolClass = SchoolClass::query()->create([
                        'subject_id' => $row['subject_id'],
                        'class_group_id' => $group->id,
                        'teacher_id' => $row['teacher_id'],
                    ]);
                } else {
                    $previousTeacherId = $schoolClass->teacher_id;
                    $schoolClass->teacher_id = $row['teacher_id'];
                    $schoolClass->save();

                    if ($previousTeacherId !== $row['teacher_id']) {
                        $this->syncRegularSlotsTeacher($schoolClass, $row['teacher_id']);
                    }
                }
                $keptIds[] = $schoolClass->id;
            }

            $removable = SchoolClass::query()
                ->with('subject:id,name')
                ->where('class_group_id', $group->id)
                ->whereNotIn('id', $keptIds)
                ->get();

            $blocked = [];
            $toDelete = [];
            foreach ($removable as $schoolClass) {
                if ($schoolClass->schedules()->exists()) {
                    $blocked[] = $schoolClass->subject?->name ?? ('#'.$schoolClass->subject_id);

                    continue;
                }
                $toDelete[] = $schoolClass;
            }

            if ($blocked !== []) {
                throw ValidationException::withMessages([
                    'classes' => 'No se pueden quitar materias con horario: '.implode(', ', $blocked).'. Quita primero los bloques.',
                ]);
            }

            foreach ($toDelete as $schoolClass) {
                $schoolClass->delete();
            }

            return $this->forGroup($group->fresh());
        });
    }

    private function syncRegularSlotsTeacher(SchoolClass $schoolClass, ?int $teacherId): void
    {
        Schedule::query()
            ->where('school_class_id', $schoolClass->id)
            ->where('schedule_type', 'regular')
            ->update(['teacher_id' => $teacherId]);
    }
}

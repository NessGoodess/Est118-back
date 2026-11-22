<?php

namespace App\Services\Schedules;

use App\Models\SchoolClass;
use App\Models\Subject;

class ScheduleWorkloadAnalyzer
{
    /**
     * Compara bloques regulares planeados vs subjects.weekly_hours.
     * Solo aviso: no bloquea el import.
     *
     * @param  list<array<string, mixed>>  $planned
     * @return list<array{school_class_id: int, subject: string, group: string, expected: int, actual: int, label: string}>
     */
    public function warnings(array $planned): array
    {
        $counts = [];
        foreach ($planned as $row) {
            if (($row['schedule_type'] ?? 'regular') !== 'regular') {
                continue;
            }
            if (($row['workshop_id'] ?? null) !== null) {
                continue;
            }
            $classId = (int) ($row['school_class_id'] ?? 0);
            if ($classId <= 0) {
                continue;
            }
            $counts[$classId] = ($counts[$classId] ?? 0) + 1;
        }

        if ($counts === []) {
            return [];
        }

        $classes = SchoolClass::query()
            ->with(['subject:id,name,weekly_hours', 'classGroup.gradeLevel:id,name'])
            ->whereIn('id', array_keys($counts))
            ->get()
            ->keyBy('id');

        $warnings = [];
        foreach ($counts as $classId => $actual) {
            /** @var SchoolClass|null $class */
            $class = $classes->get($classId);
            $expected = $class?->subject?->weekly_hours;
            if ($expected === null) {
                continue;
            }
            $expected = (int) $expected;
            if ($expected <= 0 || $actual === $expected) {
                continue;
            }

            $subjectName = $class->subject?->name ?? 'Materia';
            $grade = $class->classGroup?->gradeLevel?->name ?? '';
            $letter = $class->classGroup?->name ?? '';
            $group = trim($grade.' '.$letter) ?: 'Grupo';

            $warnings[] = [
                'school_class_id' => $classId,
                'subject' => $subjectName,
                'group' => $group,
                'expected' => $expected,
                'actual' => $actual,
                'label' => "{$group} · {$subjectName}: {$actual} bloques vs {$expected} h/sem esperadas",
            ];
        }

        usort($warnings, fn ($a, $b) => strcmp($a['label'], $b['label']));

        return $warnings;
    }
}

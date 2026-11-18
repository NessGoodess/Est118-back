<?php

namespace App\Services\Schedules\Excel;

use App\Enums\AdmissionWorkshop;
use App\Models\AcademicYear;
use App\Models\ClassGroup;
use App\Models\SchoolClass;
use App\Models\Subject;

class GroupScheduleParser
{
    public function __construct(
        private readonly ScheduleWorkbookReader $reader,
        private readonly SubjectMatcher $subjects,
        private readonly Subject $tecnologia,
    ) {}

    /**
     * @return list<array<string, mixed>>
     */
    public function parse(string $path, AcademicYear $year): array
    {
        $spreadsheet = $this->reader->load($path);
        $rows = [];

        foreach ($spreadsheet->getWorksheetIterator() as $sheet) {
            $group = $this->resolveGroupFromTitle($sheet->getTitle(), $year);
            if (! $group) {
                continue;
            }

            foreach ($this->reader->readGrid($sheet) as $cell) {
                $subject = $this->subjects->match($cell['value'], $group->gradeLevel?->name);
                if (! $subject) {
                    continue;
                }

                $isTech = $subject->id === $this->tecnologia->id
                    || AdmissionWorkshop::normalize($subject->name) === AdmissionWorkshop::normalize('Tecnología');

                $schoolClass = SchoolClass::query()->firstOrCreate(
                    [
                        'subject_id' => $subject->id,
                        'class_group_id' => $group->id,
                    ],
                    ['teacher_id' => null]
                );

                if ($isTech) {
                    if ($schoolClass->teacher_id !== null) {
                        $schoolClass->teacher_id = null;
                        $schoolClass->save();
                    }
                    continue;
                }

                $rows[] = [
                    'school_class_id' => $schoolClass->id,
                    'workshop_id' => null,
                    'classroom_id' => null,
                    'teacher_id' => $schoolClass->teacher_id,
                    'day' => $cell['day'],
                    'start_time' => $cell['start_time'],
                    'end_time' => $cell['end_time'],
                    'schedule_type' => 'regular',
                ];
            }
        }

        $spreadsheet->disconnectWorksheets();
        unset($spreadsheet);
        gc_collect_cycles();

        return $rows;
    }

    private function resolveGroupFromTitle(string $title, AcademicYear $year): ?ClassGroup
    {
        if (! preg_match('/^\s*([123])\s*[°º]?\s*([A-Ha-h])\s*$/u', $title, $m)) {
            return null;
        }

        $gradeName = $m[1].'°';
        $letter = strtoupper($m[2]);

        return ClassGroup::query()
            ->with('gradeLevel')
            ->where('academic_year_id', $year->id)
            ->where('name', $letter)
            ->whereHas('gradeLevel', fn ($q) => $q->where('name', $gradeName))
            ->first();
    }
}

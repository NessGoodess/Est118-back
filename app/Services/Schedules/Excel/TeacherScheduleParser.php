<?php

namespace App\Services\Schedules\Excel;

use App\Enums\AdmissionWorkshop;
use App\Models\AcademicYear;
use App\Models\ClassGroup;
use App\Models\Classroom;
use App\Models\Schedule;
use App\Models\SchoolClass;
use App\Models\Subject;
use App\Models\Teacher;
use App\Models\Workshop;
use Illuminate\Support\Collection;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;

class TeacherScheduleParser
{
    /** @var list<string> */
    private array $workshopSheets = [];

    /** @var list<array{excel: string, id: int, name: string}> */
    private array $workshopMatches = [];

    private int $teachersAssigned = 0;

    /**
     * @param  Collection<int, Workshop>  $workshops
     */
    public function __construct(
        private readonly ScheduleWorkbookReader $reader,
        private readonly TeacherMatcher $teachers,
        private readonly Subject $tecnologia,
        private readonly Collection $workshops,
    ) {}

    /**
     * @return list<array<string, mixed>>
     */
    public function parseWorkshops(string $path, AcademicYear $year): array
    {
        $spreadsheet = $this->reader->load($path);
        $rows = [];

        foreach ($spreadsheet->getWorksheetIterator() as $sheet) {
            if ($this->teachers->isIgnoredTitle($sheet->getTitle())) {
                continue;
            }

            $teacher = $this->teachers->match($sheet->getTitle());
            $workshop = $this->detectWorkshop($sheet);
            if (! $workshop) {
                continue;
            }

            $title = trim($sheet->getTitle());
            $this->workshopSheets[] = $title.' → '.$workshop->name;
            $this->workshopMatches[] = [
                'excel' => $title,
                'id' => $workshop->id,
                'name' => $workshop->name,
            ];

            $classroom = $this->matchClassroom($workshop);
            foreach ($this->reader->readGrid($sheet) as $cell) {
                $letters = $this->reader->parseLetterBlock($cell['value']);
                if ($letters === null) {
                    continue;
                }

                foreach ($letters['letters'] as $letter) {
                    $group = $this->findGroup($year, $letter, $letters['grade']);
                    if (! $group) {
                        continue;
                    }

                    $schoolClass = SchoolClass::query()->firstOrCreate(
                        [
                            'subject_id' => $this->tecnologia->id,
                            'class_group_id' => $group->id,
                        ],
                        ['teacher_id' => null]
                    );

                    $rows[] = [
                        'school_class_id' => $schoolClass->id,
                        'workshop_id' => $workshop->id,
                        'classroom_id' => $classroom?->id,
                        'teacher_id' => $teacher?->id,
                        'day' => $cell['day'],
                        'start_time' => $cell['start_time'],
                        'end_time' => $cell['end_time'],
                        'schedule_type' => 'workshop',
                    ];
                }
            }
        }

        $spreadsheet->disconnectWorksheets();
        unset($spreadsheet);
        gc_collect_cycles();

        return $rows;
    }

    public function assignRegularTeachers(string $path, AcademicYear $year): void
    {
        $spreadsheet = $this->reader->load($path);
        foreach ($spreadsheet->getWorksheetIterator() as $sheet) {
            if ($this->teachers->isIgnoredTitle($sheet->getTitle())) {
                continue;
            }
            if ($this->detectWorkshop($sheet)) {
                continue;
            }
            $teacher = $this->teachers->match($sheet->getTitle());
            if (! $teacher) {
                continue;
            }
            $this->assignRegularTeacherSlots($sheet, $teacher, $year);
        }
        $spreadsheet->disconnectWorksheets();
        unset($spreadsheet);
        gc_collect_cycles();
    }

    /**
     * @return list<string>
     */
    public function workshopSheets(): array
    {
        return $this->workshopSheets;
    }

    /**
     * @return list<array{excel: string, id: int, name: string}>
     */
    public function workshopMatches(): array
    {
        return $this->workshopMatches;
    }

    public function teachersAssigned(): int
    {
        return $this->teachersAssigned;
    }

    private function assignRegularTeacherSlots(Worksheet $sheet, Teacher $teacher, AcademicYear $year): void
    {
        foreach ($this->reader->readGrid($sheet) as $cell) {
            $letters = $this->reader->parseLetterBlock($cell['value']);
            if ($letters === null) {
                continue;
            }

            foreach ($letters['letters'] as $letter) {
                $group = $this->findGroup($year, $letter, $letters['grade']);
                if (! $group) {
                    continue;
                }

                $schedules = Schedule::query()
                    ->with('schoolClass')
                    ->where('schedule_type', 'regular')
                    ->where('day', $cell['day'])
                    ->where('start_time', $cell['start_time'])
                    ->whereHas('schoolClass', fn ($q) => $q->where('class_group_id', $group->id))
                    ->get();

                foreach ($schedules as $schedule) {
                    if ((int) $schedule->teacher_id !== (int) $teacher->id) {
                        $schedule->teacher_id = $teacher->id;
                        $schedule->save();
                        $this->teachersAssigned++;
                    }
                    if ($schedule->schoolClass && $schedule->schoolClass->teacher_id === null) {
                        $schedule->schoolClass->teacher_id = $teacher->id;
                        $schedule->schoolClass->save();
                    }
                }
            }
        }
    }

    private function detectWorkshop(Worksheet $sheet): ?Workshop
    {
        $haystack = $sheet->getTitle();
        for ($row = 1; $row <= 20; $row++) {
            for ($col = 1; $col <= ScheduleWorkbookReader::GRID_MAX_COL; $col++) {
                $haystack .= ' '.$this->reader->cell($sheet, $col, $row);
            }
        }
        $normalized = AdmissionWorkshop::normalize($haystack);

        foreach ($this->workshops as $workshop) {
            $name = AdmissionWorkshop::normalize($workshop->name);
            if ($name !== '' && str_contains($normalized, $name)) {
                return $workshop;
            }
            if ($workshop->code && str_contains($normalized, AdmissionWorkshop::normalize($workshop->code))) {
                return $workshop;
            }
        }

        $enum = AdmissionWorkshop::fromName($haystack);

        return $enum
            ? $this->workshops->firstWhere('code', $enum->code())
            : null;
    }

    private function matchClassroom(Workshop $workshop): ?Classroom
    {
        $needle = AdmissionWorkshop::normalize($workshop->name);

        return Classroom::query()->get()->first(function (Classroom $room) use ($needle) {
            return str_contains(AdmissionWorkshop::normalize($room->name), $needle);
        });
    }

    private function findGroup(AcademicYear $year, string $letter, string $grade): ?ClassGroup
    {
        return ClassGroup::query()
            ->where('academic_year_id', $year->id)
            ->where('name', $letter)
            ->whereHas('gradeLevel', fn ($q) => $q->where('name', $grade.'°'))
            ->first();
    }
}

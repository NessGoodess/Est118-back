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
            $sheetWorkshops = $this->detectWorkshopsOnSheet($sheet);
            if ($sheetWorkshops === []) {
                continue;
            }

            $title = trim($sheet->getTitle());
            $headerMap = $this->buildHeaderWorkshopMap($sheet, $sheetWorkshops);
            $defaultWorkshop = $sheetWorkshops[0];

            $labels = array_map(
                fn (Workshop $w) => $w->name,
                $sheetWorkshops
            );
            $this->workshopSheets[] = $title.' → '.implode(' + ', $labels);
            foreach ($sheetWorkshops as $workshop) {
                $this->workshopMatches[] = [
                    'excel' => $title,
                    'id' => $workshop->id,
                    'name' => $workshop->name,
                ];
            }

            foreach ($this->reader->readGrid($sheet) as $cell) {
                $letters = $this->reader->parseLetterBlock($cell['value']);
                if ($letters === null) {
                    continue;
                }

                foreach ($letters['letters'] as $letter) {
                    $workshop = $this->resolveWorkshopForCell(
                        (string) $cell['value'],
                        $letters['grade'],
                        $letter,
                        $headerMap,
                        $sheetWorkshops,
                        $defaultWorkshop,
                    );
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

                    $classroom = $this->matchClassroomForCell((string) $cell['value'], $workshop);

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
            // Hojas con taller (aunque mixtas) no asignan materias regulares desde la grilla de letras.
            if ($this->detectWorkshopsOnSheet($sheet) !== []) {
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
                    // Titular de la materia = school_classes.teacher_id (Fase 3).
                    if ($schedule->schoolClass
                        && (int) $schedule->schoolClass->teacher_id !== (int) $teacher->id) {
                        $schedule->schoolClass->teacher_id = $teacher->id;
                        $schedule->schoolClass->save();
                    }
                }
            }
        }
    }

    /**
     * @return list<Workshop>
     */
    private function detectWorkshopsOnSheet(Worksheet $sheet): array
    {
        $haystack = $sheet->getTitle();
        for ($row = 1; $row <= 25; $row++) {
            for ($col = 1; $col <= ScheduleWorkbookReader::GRID_MAX_COL; $col++) {
                $haystack .= ' '.$this->reader->cell($sheet, $col, $row);
            }
        }
        $normalized = AdmissionWorkshop::normalize($haystack);
        $found = [];
        $seen = [];

        foreach ($this->workshops as $workshop) {
            $name = AdmissionWorkshop::normalize($workshop->name);
            $hit = ($name !== '' && str_contains($normalized, $name))
                || ($workshop->code && str_contains($normalized, AdmissionWorkshop::normalize($workshop->code)));
            if (! $hit) {
                $enum = AdmissionWorkshop::fromName($workshop->name);
                $hit = $enum && str_contains($normalized, AdmissionWorkshop::normalize($enum->value));
            }
            if ($hit && ! isset($seen[$workshop->id])) {
                $seen[$workshop->id] = true;
                $found[] = $workshop;
            }
        }

        return $found;
    }

    /**
     * Mapa grado|letra → taller según la tabla del encabezado (Informática 1A/B/C, Diseño 1H…).
     *
     * @param  list<Workshop>  $sheetWorkshops
     * @return array<string, Workshop>
     */
    private function buildHeaderWorkshopMap(Worksheet $sheet, array $sheetWorkshops): array
    {
        if (count($sheetWorkshops) <= 1) {
            return [];
        }

        $map = [];
        for ($row = 1; $row <= 25; $row++) {
            $rowWorkshops = [];
            $rowBlocks = [];
            for ($col = 1; $col <= ScheduleWorkbookReader::GRID_MAX_COL; $col++) {
                $value = $this->reader->cell($sheet, $col, $row);
                if ($value === '') {
                    continue;
                }
                $workshop = $this->matchWorkshopInText($value, $sheetWorkshops);
                if ($workshop) {
                    $rowWorkshops[] = $workshop;
                }
                $block = $this->reader->parseLetterBlock($value);
                if ($block) {
                    $rowBlocks[] = $block;
                }
            }
            if ($rowWorkshops === [] || $rowBlocks === []) {
                continue;
            }
            // Una fila típica: INFORMÁTICA | 1° A | 1° B | 1° C
            $workshop = $rowWorkshops[0];
            foreach ($rowBlocks as $block) {
                foreach ($block['letters'] as $letter) {
                    $map[$block['grade'].'|'.$letter] = $workshop;
                }
            }
        }

        return $map;
    }

    /**
     * @param  array<string, Workshop>  $headerMap
     * @param  list<Workshop>  $sheetWorkshops
     */
    private function resolveWorkshopForCell(
        string $cellValue,
        string $grade,
        string $letter,
        array $headerMap,
        array $sheetWorkshops,
        Workshop $default,
    ): Workshop {
        $key = $grade.'|'.$letter;
        if (isset($headerMap[$key])) {
            return $headerMap[$key];
        }

        if (count($sheetWorkshops) === 1) {
            return $sheetWorkshops[0];
        }

        $norm = AdmissionWorkshop::normalize($cellValue);
        $hasTaller = str_contains($norm, 'taller');
        $hasMedios = str_contains($norm, 'medios') || str_contains($norm, 'aulademedios');

        // «Taller» sin «medios» → preferir Diseño; «Aula de Medios» → Informática.
        if ($hasTaller && ! $hasMedios) {
            foreach ($sheetWorkshops as $workshop) {
                if (str_contains(AdmissionWorkshop::normalize($workshop->name), 'diseno')) {
                    return $workshop;
                }
            }
        }
        if ($hasMedios) {
            foreach ($sheetWorkshops as $workshop) {
                $n = AdmissionWorkshop::normalize($workshop->name);
                if (str_contains($n, 'informat') || str_contains($n, 'medio')) {
                    return $workshop;
                }
            }
        }

        return $default;
    }

    /**
     * @param  list<Workshop>  $sheetWorkshops
     */
    private function matchWorkshopInText(string $value, array $sheetWorkshops): ?Workshop
    {
        $normalized = AdmissionWorkshop::normalize($value);
        if ($normalized === '' || strlen($normalized) < 4) {
            return null;
        }

        foreach ($sheetWorkshops as $workshop) {
            $name = AdmissionWorkshop::normalize($workshop->name);
            if ($name !== '' && str_contains($normalized, $name)) {
                return $workshop;
            }
            if ($workshop->code && str_contains($normalized, AdmissionWorkshop::normalize($workshop->code))) {
                return $workshop;
            }
        }

        return null;
    }

    private function matchClassroomForCell(string $cellValue, Workshop $workshop): ?Classroom
    {
        $norm = AdmissionWorkshop::normalize($cellValue);
        if (str_contains($norm, 'medios') || str_contains($norm, 'aulademedios')) {
            $medios = Classroom::query()->get()->first(function (Classroom $room) {
                $n = AdmissionWorkshop::normalize($room->name);

                return str_contains($n, 'medios') || str_contains($n, 'media');
            });
            if ($medios) {
                return $medios;
            }
        }
        if (str_contains($norm, 'dibujo')) {
            $dibujo = Classroom::query()->get()->first(function (Classroom $room) {
                return str_contains(AdmissionWorkshop::normalize($room->name), 'dibujo');
            });
            if ($dibujo) {
                return $dibujo;
            }
        }

        return $this->matchClassroom($workshop);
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

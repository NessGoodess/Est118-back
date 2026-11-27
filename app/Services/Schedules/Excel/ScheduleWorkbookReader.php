<?php

namespace App\Services\Schedules\Excel;

use App\Enums\AdmissionWorkshop;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Reader\IReadFilter;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;

class ScheduleWorkbookReader
{
    /** @var list<string> */
    public const DAYS = ['Lunes', 'Martes', 'Miércoles', 'Jueves', 'Viernes'];

    public const GRID_MAX_ROW = 50;

    /** Hasta col N: en docentes VIERNES va en la 14; en grupos PROFESORES/AULA en 13–14. */
    public const GRID_MAX_COL = 16;

    public function load(string $path): Spreadsheet
    {
        $reader = IOFactory::createReaderForFile($path);
        // readDataOnly omite mergeCells; hace falta el merge para expandir filas unidas.
        $reader->setReadDataOnly(false);
        $reader->setIncludeCharts(false);
        if (method_exists($reader, 'setReadEmptyCells')) {
            $reader->setReadEmptyCells(false);
        }
        if (method_exists($reader, 'setReadFilter')) {
            $maxRow = self::GRID_MAX_ROW;
            $maxCol = self::GRID_MAX_COL;
            $reader->setReadFilter(new class($maxRow, $maxCol) implements IReadFilter
            {
                public function __construct(private int $maxRow, private int $maxCol) {}

                public function readCell($columnAddress, $row, $worksheetName = '')
                {
                    if ($row > $this->maxRow) {
                        return false;
                    }

                    return Coordinate::columnIndexFromString((string) $columnAddress) <= $this->maxCol;
                }
            });
        }

        $spreadsheet = $reader->load($path);
        foreach ($spreadsheet->getWorksheetIterator() as $sheet) {
            $this->expandMerges($sheet);
        }

        return $spreadsheet;
    }

    public function expandMerges(Worksheet $sheet): void
    {
        foreach ($sheet->getMergeCells() as $range) {
            [$start, $end] = Coordinate::rangeBoundaries($range);
            $startCol = (int) $start[0];
            $startRow = (int) $start[1];
            $endCol = min((int) $end[0], self::GRID_MAX_COL);
            $endRow = min((int) $end[1], self::GRID_MAX_ROW);
            $value = trim($this->cell($sheet, $startCol, $startRow));
            if ($value === '') {
                continue;
            }
            for ($col = $startCol; $col <= $endCol; $col++) {
                for ($row = $startRow; $row <= $endRow; $row++) {
                    if ($col === $startCol && $row === $startRow) {
                        continue;
                    }
                    if (trim($this->cell($sheet, $col, $row)) === '') {
                        $sheet->setCellValue(Coordinate::stringFromColumnIndex($col).$row, $value);
                    }
                }
            }
        }
    }

    /**
     * @return list<array{day:string,start_time:string,end_time:string,value:string}>
     */
    public function readGrid(Worksheet $sheet): array
    {
        $highestRow = min((int) $sheet->getHighestDataRow(), self::GRID_MAX_ROW);
        $highestCol = min(Coordinate::columnIndexFromString($sheet->getHighestDataColumn() ?: 'A'), self::GRID_MAX_COL);

        $headerRow = 1;
        $dayByCol = [];
        $horaCols = [];
        for ($row = 1; $row <= min(25, $highestRow); $row++) {
            $found = [];
            $horas = [];
            for ($col = 1; $col <= $highestCol; $col++) {
                $raw = trim($this->cell($sheet, $col, $row));
                if (AdmissionWorkshop::normalize($raw) === 'hora') {
                    $horas[] = $col;
                }
                $day = $this->matchDay($raw);
                if ($day) {
                    $found[$col] = $day;
                }
            }
            if (count($found) >= 3) {
                $headerRow = $row;
                $dayByCol = $found;
                $horaCols = $horas;
                break;
            }
        }

        if ($dayByCol === []) {
            return [];
        }

        $timeColByDayCol = [];
        foreach ($dayByCol as $col => $day) {
            $timeCol = 1;
            foreach ($horaCols as $horaCol) {
                if ($horaCol < $col) {
                    $timeCol = $horaCol;
                }
            }
            $timeColByDayCol[$col] = $timeCol;
        }

        $cells = [];
        for ($row = $headerRow + 1; $row <= $highestRow; $row++) {
            foreach ($dayByCol as $col => $day) {
                $value = trim($this->cell($sheet, $col, $row));
                if ($value === '') {
                    continue;
                }
                $times = $this->parseTimeRange(trim($this->cell($sheet, $timeColByDayCol[$col], $row)));
                if (! $times) {
                    continue;
                }
                $cells[] = [
                    'day' => $day,
                    'start_time' => $times[0],
                    'end_time' => $times[1],
                    'value' => $value,
                ];
            }
        }

        return $cells;
    }

    public function cell(Worksheet $sheet, int $col, int $row): string
    {
        $coord = Coordinate::stringFromColumnIndex($col).$row;

        return (string) $sheet->getCell($coord)->getFormattedValue();
    }

    public function matchDay(string $value): ?string
    {
        $normalized = AdmissionWorkshop::normalize($value);
        foreach (self::DAYS as $day) {
            if (AdmissionWorkshop::normalize($day) === $normalized) {
                return $day;
            }
        }

        return null;
    }

    /**
     * @return array{0:string,1:string}|null
     */
    public function parseTimeRange(string $value): ?array
    {
        if (preg_match('/(\d{1,2}:\d{2})\s*[-–—a]\s*(\d{1,2}:\d{2})/u', $value, $m)) {
            return [$this->normalizeTime($m[1]), $this->normalizeTime($m[2])];
        }

        return null;
    }

    /**
     * Extrae grado + letras de grupo (1A, 1 ABC, 2 DEF, 1H).
     * Ignora sufijos de salón («Aula de Medios», «Taller») para no tomar la A de «Aula».
     *
     * @return array{grade:string,letters:list<string>}|null
     */
    public function parseLetterBlock(string $value): ?array
    {
        $head = $this->letterBlockHead($value);
        if ($head === '') {
            return null;
        }

        // Grado + solo letras sueltas o bloque compacto (ABC / DEF), sin palabras.
        if (! preg_match(
            '/([123])\s*[°º]?\s*([A-Ha-h](?:[\s,.\-\/]*[A-Ha-h])*)/u',
            $head,
            $m
        )) {
            return null;
        }

        preg_match_all('/[A-Ha-h]/u', $m[2], $letters);

        $unique = array_values(array_unique(array_map('strtoupper', $letters[0] ?? [])));
        if ($unique === []) {
            return null;
        }

        return [
            'grade' => $m[1],
            'letters' => $unique,
        ];
    }

    /**
     * Recorta el valor al prefijo de grupos, antes de «Aula», «Taller», etc.
     */
    public function letterBlockHead(string $value): string
    {
        $trimmed = trim($value);
        if ($trimmed === '') {
            return '';
        }

        $parts = preg_split(
            '/\b(aula|taller|medios|dibujo|laboratorio|salon|salón)\b/iu',
            $trimmed,
            2
        );

        return trim((string) ($parts[0] ?? $trimmed));
    }

    public function isIgnorableCell(string $normalized): bool
    {
        foreach (['receso', 'honores', 'observaciones', 'comision', 'atencionapadres', 'recibio', 'profesores'] as $skip) {
            if ($normalized === $skip || str_starts_with($normalized, $skip)) {
                return true;
            }
        }

        return false;
    }

    private function normalizeTime(string $time): string
    {
        [$h, $m] = array_pad(explode(':', $time), 2, '00');

        return sprintf('%02d:%02d:00', (int) $h, (int) $m);
    }
}

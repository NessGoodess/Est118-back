<?php

namespace App\Services\Bells;

use App\Enums\BellEventKind;
use App\Models\AcademicYear;
use App\Models\Schedule;

class BellScheduleSuggestService
{
    /**
     * Unique published class-change times for a cycle.
     *
     * @return list<array{time: string, kind: string, label: string, enabled: bool}>
     */
    public function suggest(AcademicYear $year): array
    {
        $rows = Schedule::query()
            ->where('status', 'published')
            ->whereHas(
                'schoolClass.classGroup',
                fn ($query) => $query->where('academic_year_id', $year->id)
            )
            ->get(['start_time', 'end_time']);

        $starts = [];
        $ends = [];
        foreach ($rows as $row) {
            $start = $this->normalizeTime((string) $row->start_time);
            $end = $this->normalizeTime((string) $row->end_time);
            if ($start !== '') {
                $starts[$start] = true;
            }
            if ($end !== '') {
                $ends[$end] = true;
            }
        }

        ksort($ends);
        ksort($starts);
        $events = [];
        $order = 0;
        foreach (array_keys($ends) as $time) {
            $events[] = [
                'time' => $time,
                'kind' => BellEventKind::PeriodEnd->value,
                'label' => 'Fin de hora',
                'enabled' => true,
                'sort_order' => $order++,
            ];
        }

        $firstStart = array_key_first($starts);
        if (is_string($firstStart) && $firstStart !== '' && ! isset($ends[$firstStart])) {
            array_unshift($events, [
                'time' => $firstStart,
                'kind' => BellEventKind::Entrance->value,
                'label' => 'Entrada',
                'enabled' => true,
                'sort_order' => 0,
            ]);
            foreach ($events as $i => $_) {
                $events[$i]['sort_order'] = $i;
            }
        }

        return $events;
    }

    private function normalizeTime(string $time): string
    {
        if (preg_match('/^(\d{2}:\d{2}:\d{2})/', $time, $m)) {
            return $m[1];
        }
        if (preg_match('/^(\d{1,2}):(\d{2})/', $time, $m)) {
            return sprintf('%02d:%02d:00', (int) $m[1], (int) $m[2]);
        }

        return '';
    }
}

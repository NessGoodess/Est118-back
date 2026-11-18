<?php

namespace App\Services\Schedules\Excel;

final class NameResolution
{
    /** @var array<string, array{excel: string, id: int, name: string}> */
    private array $matched = [];

    /** @var array<string, array{excel: string, candidates: list<array{id: int, name: string}>}> */
    private array $ambiguous = [];

    /** @var array<string, array{excel: string}> */
    private array $unmatched = [];

    /** @var array<string, true> */
    private array $omitted = [];

    public function recordMatched(string $excel, int $id, string $name): void
    {
        $key = $this->key($excel);
        if ($key === '' || isset($this->matched[$key]) || isset($this->omitted[$key])) {
            return;
        }
        unset($this->ambiguous[$key], $this->unmatched[$key]);
        $this->matched[$key] = ['excel' => $excel, 'id' => $id, 'name' => $name];
    }

    /**
     * @param  list<array{id: int, name: string}>  $candidates
     */
    public function recordAmbiguous(string $excel, array $candidates): void
    {
        $key = $this->key($excel);
        if ($key === '' || isset($this->matched[$key]) || isset($this->omitted[$key])) {
            return;
        }
        unset($this->unmatched[$key]);
        $this->ambiguous[$key] = ['excel' => $excel, 'candidates' => $candidates];
    }

    public function recordUnmatched(string $excel): void
    {
        $key = $this->key($excel);
        if ($key === '' || isset($this->matched[$key]) || isset($this->ambiguous[$key]) || isset($this->omitted[$key])) {
            return;
        }
        $this->unmatched[$key] = ['excel' => $excel];
    }

    public function recordOmitted(string $excel): void
    {
        $key = $this->key($excel);
        if ($key === '') {
            return;
        }
        unset($this->matched[$key], $this->ambiguous[$key], $this->unmatched[$key]);
        $this->omitted[$key] = true;
    }

    /**
     * @return array{matched: list<array{excel: string, id: int, name: string}>, ambiguous: list<array{excel: string, candidates: list<array{id: int, name: string}>}>, unmatched: list<array{excel: string}>}
     */
    public function toArray(): array
    {
        return [
            'matched' => array_values($this->matched),
            'ambiguous' => array_values($this->ambiguous),
            'unmatched' => array_values($this->unmatched),
        ];
    }

    /**
     * @return list<string>
     */
    public function unresolvedLabels(): array
    {
        $labels = [];
        foreach ($this->ambiguous as $row) {
            $labels[] = $row['excel'];
        }
        foreach ($this->unmatched as $row) {
            $labels[] = $row['excel'];
        }

        return array_values($labels);
    }

    public function hasUnresolved(): bool
    {
        return $this->ambiguous !== [] || $this->unmatched !== [];
    }

    /**
     * @param  array<string, int|null>  $map
     * @return array{0: bool, 1: int|null}
     */
    public static function lookupMap(array $map, string $excel): array
    {
        if (array_key_exists($excel, $map)) {
            return [true, $map[$excel]];
        }
        $trimmed = trim($excel);
        if ($trimmed !== $excel && array_key_exists($trimmed, $map)) {
            return [true, $map[$trimmed]];
        }

        return [false, null];
    }

    private function key(string $excel): string
    {
        return mb_strtolower(trim($excel));
    }
}

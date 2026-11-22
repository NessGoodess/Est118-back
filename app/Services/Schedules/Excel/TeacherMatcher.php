<?php

namespace App\Services\Schedules\Excel;

use App\Enums\AdmissionWorkshop;
use App\Enums\TeacherStatus;
use App\Models\Teacher;
use Illuminate\Support\Collection;

class TeacherMatcher
{
    /** @var list<string> */
    private const IGNORED_TITLES = [
        'atencion',
        'atenciones',
        'observaciones',
        'indice',
        'index',
        'portada',
    ];

    /** @var Collection<int, Teacher>|null */
    private ?Collection $teachers = null;

    private NameResolution $resolution;

    /**
     * @param  array<string, int|null>  $overrides
     */
    public function __construct(
        private readonly array $overrides = [],
    ) {
        $this->resolution = new NameResolution;
    }

    public function isIgnoredTitle(string $sheetTitle): bool
    {
        $title = trim($sheetTitle);
        if ($title === '' || str_starts_with($title, '_')) {
            return true;
        }

        $normalized = AdmissionWorkshop::normalize($title);
        if ($normalized === '') {
            return true;
        }

        foreach (self::IGNORED_TITLES as $skip) {
            if ($normalized === $skip || str_starts_with($normalized, $skip)) {
                return true;
            }
        }

        return false;
    }

    public function match(string $sheetTitle): ?Teacher
    {
        if ($this->isIgnoredTitle($sheetTitle)) {
            return null;
        }

        $label = trim($sheetTitle);
        [$mapped, $mappedId] = NameResolution::lookupMap($this->overrides, $label);
        if ($mapped) {
            if ($mappedId === null) {
                $this->resolution->recordOmitted($label);

                return null;
            }
            // Solo docentes activos: un mapa a baja no asigna.
            $teacher = $this->teachers()->firstWhere('id', $mappedId);
            if ($teacher) {
                $this->resolution->recordMatched($label, $teacher->id, $this->displayName($teacher));

                return $teacher;
            }
            $this->resolution->recordUnmatched($label);

            return null;
        }

        $needle = AdmissionWorkshop::normalize($label);
        $ranked = [];

        foreach ($this->teachers() as $teacher) {
            $rank = $this->rank($needle, $teacher);
            if ($rank === null) {
                continue;
            }
            $ranked[$rank][] = $teacher;
        }

        ksort($ranked);
        foreach ($ranked as $hits) {
            if (count($hits) === 1) {
                $teacher = $hits[0];
                $this->resolution->recordMatched($label, $teacher->id, $this->displayName($teacher));

                return $teacher;
            }
            if (count($hits) > 1) {
                $this->resolution->recordAmbiguous($label, array_map(
                    fn (Teacher $teacher) => ['id' => $teacher->id, 'name' => $this->displayName($teacher)],
                    $hits
                ));

                return null;
            }
        }

        $this->resolution->recordUnmatched($label);

        return null;
    }

    /**
     * @return array{matched: list<array{excel: string, id: int, name: string}>, ambiguous: list<array{excel: string, candidates: list<array{id: int, name: string}>}>, unmatched: list<array{excel: string}>}
     */
    public function resolution(): array
    {
        return $this->resolution->toArray();
    }

    /**
     * @return list<string>
     */
    public function unmatched(): array
    {
        return $this->resolution->unresolvedLabels();
    }

    public function hasUnresolved(): bool
    {
        return $this->resolution->hasUnresolved();
    }

    /**
     * @return Collection<int, Teacher>
     */
    private function teachers(): Collection
    {
        // Bajas / inactivos no compiten: evita ambiguos "mismo nombre" con quien ya no da clase.
        return $this->teachers ??= Teacher::query()
            ->with('profile')
            ->where('status', TeacherStatus::ACTIVE)
            ->orderBy('id')
            ->get();
    }

    private function rank(string $needle, Teacher $teacher): ?int
    {
        $first = AdmissionWorkshop::normalize($teacher->profile?->first_name ?? '');
        $last = AdmissionWorkshop::normalize($teacher->profile?->fullLastName() ?? '');
        $full = $first.$last;
        $firstTokens = $this->tokens($teacher->profile?->first_name ?? '');
        $lastTokens = $this->tokens($teacher->profile?->fullLastName() ?? '');

        if ($full !== '' && $full === $needle) {
            return 1;
        }
        if ($last !== '' && $last === $needle) {
            return 2;
        }
        if ($first !== '' && $first === $needle) {
            return 3;
        }
        if (in_array($needle, $firstTokens, true)) {
            return 4;
        }
        if (in_array($needle, $lastTokens, true)) {
            return 5;
        }
        if ($full !== '' && (str_starts_with($full, $needle) || str_starts_with($needle, $full))) {
            return 6;
        }

        return null;
    }

    /**
     * @return list<string>
     */
    private function tokens(string $value): array
    {
        $parts = preg_split('/\s+/u', trim($value)) ?: [];
        $tokens = [];
        foreach ($parts as $part) {
            $normalized = AdmissionWorkshop::normalize($part);
            if ($normalized !== '') {
                $tokens[] = $normalized;
            }
        }

        return $tokens;
    }

    private function displayName(Teacher $teacher): string
    {
        $name = $teacher->profile?->fullName();

        return is_string($name) && $name !== '' ? $name : 'Docente #'.$teacher->id;
    }
}

<?php

namespace App\Services\Schedules\Excel;

use App\Enums\AdmissionWorkshop;
use App\Models\Subject;
use Illuminate\Support\Collection;

class SubjectMatcher
{
    /** @var array<string, string> */
    private const ALIASES = [
        'formcivyetica' => 'formacioncivicayetica',
        'formacioncivicaetica' => 'formacioncivicayetica',
        'fcye' => 'formacioncivicayetica',
        'civicaetica' => 'formacioncivicayetica',
        'educfisica' => 'educacionfisica',
        'edufisica' => 'educacionfisica',
        'edfisica' => 'educacionfisica',
        'matematica' => 'matematicas',
        'epanol' => 'espanol',
        'tecnologias' => 'tecnologia',
        'socioemocionales' => 'socioemocional',
    ];

    private NameResolution $resolution;

    /**
     * @param  Collection<int, Subject>  $subjects
     * @param  array<string, int|null>  $overrides
     */
    public function __construct(
        private readonly Collection $subjects,
        private readonly Subject $tecnologia,
        private readonly ScheduleWorkbookReader $reader,
        private readonly array $overrides = [],
    ) {
        $this->resolution = new NameResolution;
    }

    public function match(string $value, ?string $gradeName = null): ?Subject
    {
        $cleaned = trim(rtrim($value, " \t:"));
        $normalized = AdmissionWorkshop::normalize($cleaned);
        if ($normalized === '' || $this->reader->isIgnorableCell($normalized) || $this->reader->parseLetterBlock($cleaned) !== null) {
            return null;
        }

        [$mapped, $mappedId] = NameResolution::lookupMap($this->overrides, $cleaned);
        if ($mapped) {
            if ($mappedId === null) {
                $this->resolution->recordOmitted($cleaned);

                return null;
            }
            $subject = $this->subjects->firstWhere('id', $mappedId);
            if ($subject) {
                $this->resolution->recordMatched($cleaned, $subject->id, $subject->name);

                return $subject;
            }
        }

        if (str_contains($normalized, 'tecnolog')) {
            $this->resolution->recordMatched($cleaned, $this->tecnologia->id, $this->tecnologia->name);

            return $this->tecnologia;
        }

        $normalized = self::ALIASES[$normalized] ?? $normalized;

        if ($normalized === 'ciencias') {
            $ciencias = $this->matchCiencias($gradeName);
            if ($ciencias) {
                $this->resolution->recordMatched($cleaned, $ciencias->id, $ciencias->name);

                return $ciencias;
            }
        }

        $exact = [];
        $contains = [];
        foreach ($this->subjects as $subject) {
            $names = $this->normalizedNames($subject);
            if ($names === []) {
                continue;
            }
            if (in_array($normalized, $names, true)) {
                $exact[] = $subject;
                continue;
            }
            foreach ($names as $name) {
                if (strlen($normalized) >= 4 && (str_contains($normalized, $name) || str_contains($name, $normalized))) {
                    $contains[] = $subject;
                    break;
                }
            }
        }

        if (count($exact) === 1) {
            $subject = $exact[0];
            $this->resolution->recordMatched($cleaned, $subject->id, $subject->name);

            return $subject;
        }
        if (count($exact) > 1) {
            $this->resolution->recordAmbiguous($cleaned, $this->candidates($exact));

            return null;
        }
        if (count($contains) === 1) {
            $subject = $contains[0];
            $this->resolution->recordMatched($cleaned, $subject->id, $subject->name);

            return $subject;
        }
        if (count($contains) > 1) {
            $this->resolution->recordAmbiguous($cleaned, $this->candidates($contains));

            return null;
        }

        $this->resolution->recordUnmatched($cleaned);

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

    private function matchCiencias(?string $gradeName): ?Subject
    {
        $want = match (true) {
            is_string($gradeName) && str_starts_with($gradeName, '1') => 'cienciasibiologia',
            is_string($gradeName) && str_starts_with($gradeName, '2') => 'cienciasiifisica',
            is_string($gradeName) && str_starts_with($gradeName, '3') => 'cienciasiiiquimica',
            default => null,
        };

        if ($want) {
            foreach ($this->subjects as $subject) {
                if (AdmissionWorkshop::normalize($subject->name) === $want) {
                    return $subject;
                }
            }
        }

        $hits = $this->subjects->filter(
            fn (Subject $subject) => str_starts_with(AdmissionWorkshop::normalize($subject->name), 'ciencias')
        );

        return $hits->count() === 1 ? $hits->first() : null;
    }

    /**
     * @param  list<Subject>  $subjects
     * @return list<array{id: int, name: string}>
     */
    private function candidates(array $subjects): array
    {
        return array_map(
            fn (Subject $subject) => ['id' => $subject->id, 'name' => $subject->name],
            $subjects
        );
    }

    /**
     * @return list<string>
     */
    private function normalizedNames(Subject $subject): array
    {
        $names = [];
        $primary = AdmissionWorkshop::normalize($subject->name);
        if ($primary !== '') {
            $names[] = $primary;
        }
        foreach ($subject->aliases ?? [] as $alias) {
            $normalized = AdmissionWorkshop::normalize((string) $alias);
            if ($normalized !== '') {
                $names[] = $normalized;
            }
        }

        return array_values(array_unique($names));
    }
}

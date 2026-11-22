<?php

namespace App\Services\Schedules;

final class ScheduleImportSummary
{
    /**
     * @param  list<array<string, mixed>>  $preview
     * @param  list<string>  $workshopSheets
     * @param  list<string>  $unmatchedSubjects
     * @param  list<string>  $unmatchedTeachers
     * @param  list<array{type: string, day: string, start_time: string, end_time: string, label: string}>  $conflicts
     * @param  array{matched: list<array<string, mixed>>, ambiguous: list<array<string, mixed>>, unmatched: list<array<string, mixed>>}  $subjects
     * @param  array{matched: list<array<string, mixed>>, ambiguous: list<array<string, mixed>>, unmatched: list<array<string, mixed>>}  $teachers
     * @param  array{matched: list<array<string, mixed>>, unmatched: list<array<string, mixed>>}  $workshops
     * @param  array{subjects: list<array{id: int, name: string}>, teachers: list<array{id: int, name: string}>}  $catalog
     * @param  list<array{school_class_id: int, subject: string, group: string, expected: int, actual: int, label: string}>  $workloadWarnings
     */
    public function __construct(
        public readonly bool $dryRun,
        public readonly int $planned,
        public readonly int $created,
        public readonly int $skipped,
        public readonly array $preview,
        public readonly array $workshopSheets,
        public readonly array $unmatchedSubjects,
        public readonly array $unmatchedTeachers,
        public readonly int $teachersAssigned,
        public readonly bool $canApply = true,
        public readonly array $conflicts = [],
        public readonly array $subjects = ['matched' => [], 'ambiguous' => [], 'unmatched' => []],
        public readonly array $teachers = ['matched' => [], 'ambiguous' => [], 'unmatched' => []],
        public readonly array $workshops = ['matched' => [], 'unmatched' => []],
        public readonly array $catalog = ['subjects' => [], 'teachers' => []],
        public readonly array $workloadWarnings = [],
        public readonly bool $hasPublishedSchedules = false,
        public readonly bool $requiresOverwriteConfirm = false,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'dry_run' => $this->dryRun,
            'planned' => $this->planned,
            'created' => $this->created,
            'skipped' => $this->skipped,
            'preview' => $this->preview,
            'workshop_sheets' => $this->workshopSheets,
            'unmatched_subjects' => $this->unmatchedSubjects,
            'unmatched_teachers' => $this->unmatchedTeachers,
            'teachers_assigned' => $this->teachersAssigned,
            'can_apply' => $this->canApply,
            'conflicts' => $this->conflicts,
            'workload_warnings' => $this->workloadWarnings,
            'subjects' => $this->subjects,
            'teachers' => $this->teachers,
            'workshops' => $this->workshops,
            'catalog' => $this->catalog,
            'has_published_schedules' => $this->hasPublishedSchedules,
            'requires_overwrite_confirm' => $this->requiresOverwriteConfirm,
        ];
    }
}

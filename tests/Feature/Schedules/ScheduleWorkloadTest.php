<?php

namespace Tests\Feature\Schedules;

use App\Models\AcademicYear;
use App\Models\ClassGroup;
use App\Models\GradeLevel;
use App\Models\SchoolClass;
use App\Models\Subject;
use App\Services\Schedules\ScheduleWorkloadAnalyzer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ScheduleWorkloadTest extends TestCase
{
    use RefreshDatabase;

    public function test_workload_warnings_when_hours_mismatch(): void
    {
        $year = AcademicYear::factory()->create(['is_active' => true]);
        $grade = GradeLevel::create(['name' => '2°']);
        $group = ClassGroup::create([
            'academic_year_id' => $year->id,
            'grade_level_id' => $grade->id,
            'name' => 'A',
        ]);
        $subject = Subject::query()->create([
            'name' => 'Español',
            'weekly_hours' => 5,
        ]);
        $schoolClass = SchoolClass::create([
            'subject_id' => $subject->id,
            'class_group_id' => $group->id,
        ]);

        $planned = [];
        foreach (['Lunes', 'Martes', 'Miércoles'] as $day) {
            $planned[] = [
                'school_class_id' => $schoolClass->id,
                'workshop_id' => null,
                'day' => $day,
                'start_time' => '07:00:00',
                'end_time' => '07:50:00',
                'schedule_type' => 'regular',
            ];
        }

        $warnings = app(ScheduleWorkloadAnalyzer::class)->warnings($planned);

        $this->assertCount(1, $warnings);
        $this->assertSame(5, $warnings[0]['expected']);
        $this->assertSame(3, $warnings[0]['actual']);
        $this->assertStringContainsString('Español', $warnings[0]['label']);
    }

    public function test_no_warning_without_weekly_hours(): void
    {
        $year = AcademicYear::factory()->create(['is_active' => true]);
        $grade = GradeLevel::create(['name' => '2°']);
        $group = ClassGroup::create([
            'academic_year_id' => $year->id,
            'grade_level_id' => $grade->id,
            'name' => 'A',
        ]);
        $subject = Subject::query()->create(['name' => 'Artes', 'weekly_hours' => null]);
        $schoolClass = SchoolClass::create([
            'subject_id' => $subject->id,
            'class_group_id' => $group->id,
        ]);

        $warnings = app(ScheduleWorkloadAnalyzer::class)->warnings([
            [
                'school_class_id' => $schoolClass->id,
                'workshop_id' => null,
                'day' => 'Lunes',
                'start_time' => '07:00:00',
                'end_time' => '07:50:00',
                'schedule_type' => 'regular',
            ],
        ]);

        $this->assertSame([], $warnings);
    }
}

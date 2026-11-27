<?php

namespace Tests\Feature\Schedules;

use App\Enums\EnrollmentStatus;
use App\Models\AcademicYear;
use App\Models\Attendance;
use App\Models\ClassGroup;
use App\Models\Enrollment;
use App\Models\GradeLevel;
use App\Models\Profile;
use App\Models\Schedule;
use App\Models\SchoolClass;
use App\Models\Student;
use App\Models\Subject;
use App\Models\Teacher;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

class ScheduleManualTest extends TestCase
{
    use RefreshDatabase;

    public function test_create_draft_slot_and_publish(): void
    {
        $ctx = $this->seedContext();
        $user = User::factory()->create();
        $this->grant($user, ['import schedules', 'view all schedules']);
        Sanctum::actingAs($user);

        $create = $this->postJson('/api/schedules', [
            'academic_year_id' => $ctx['year']->id,
            'class_group_id' => $ctx['group']->id,
            'subject_id' => $ctx['subject']->id,
            'teacher_id' => $ctx['teacher']->id,
            'day' => 'Martes',
            'start_time' => '08:00:00',
            'end_time' => '08:50:00',
            'schedule_type' => 'regular',
            'status' => 'draft',
        ]);

        $create->assertCreated()
            ->assertJsonPath('schedule.status', 'draft')
            ->assertJsonPath('schedule.day', 'Martes');

        $scheduleId = $create->json('schedule.id');

        $withoutDraft = $this->getJson('/api/schedules?class_group_id='.$ctx['group']->id);
        $withoutDraft->assertOk();
        $this->assertFalse(
            collect($withoutDraft->json('schedules'))->contains(fn ($row) => (int) $row['id'] === (int) $scheduleId)
        );

        $withDraft = $this->getJson('/api/schedules?class_group_id='.$ctx['group']->id.'&include_draft=1');
        $withDraft->assertOk();
        $this->assertTrue(
            collect($withDraft->json('schedules'))->contains(
                fn ($row) => (int) $row['id'] === (int) $scheduleId && ($row['status'] ?? null) === 'draft'
            )
        );

        $this->postJson('/api/schedules/publish', [
            'academic_year_id' => $ctx['year']->id,
            'class_group_id' => $ctx['group']->id,
        ])->assertOk()->assertJsonPath('published', 1);

        $this->assertSame('published', Schedule::query()->find($scheduleId)?->status);

        $this->getJson('/api/schedules?class_group_id='.$ctx['group']->id)
            ->assertOk()
            ->assertJsonFragment(['id' => $scheduleId, 'status' => 'published']);
    }

    public function test_teacher_does_not_see_drafts(): void
    {
        $ctx = $this->seedContext();
        Schedule::create([
            'school_class_id' => $ctx['schoolClass']->id,
            'teacher_id' => $ctx['teacher']->id,
            'day' => 'Miércoles',
            'start_time' => '09:00:00',
            'end_time' => '09:50:00',
            'schedule_type' => 'regular',
            'status' => 'draft',
        ]);
        Schedule::create([
            'school_class_id' => $ctx['schoolClass']->id,
            'teacher_id' => $ctx['teacher']->id,
            'day' => 'Jueves',
            'start_time' => '09:00:00',
            'end_time' => '09:50:00',
            'schedule_type' => 'regular',
            'status' => 'published',
        ]);

        $user = User::factory()->create();
        $ctx['teacher']->profile->update(['user_id' => $user->id]);
        $this->grant($user, ['view attendance', 'view own schedules']);
        Sanctum::actingAs($user);

        $response = $this->getJson('/api/schedules');
        $response->assertOk();
        $this->assertCount(1, $response->json('schedules'));
        $this->assertSame('published', $response->json('schedules.0.status'));
    }

    public function test_cannot_delete_slot_with_attendance(): void
    {
        $ctx = $this->seedContext();
        $schedule = Schedule::create([
            'school_class_id' => $ctx['schoolClass']->id,
            'teacher_id' => $ctx['teacher']->id,
            'day' => 'Viernes',
            'start_time' => '10:00:00',
            'end_time' => '10:50:00',
            'schedule_type' => 'regular',
            'status' => 'published',
        ]);

        $studentProfile = Profile::create([
            'national_id' => strtoupper(fake()->unique()->bothify('????######H?????##')),
            'first_name' => 'Alumno',
            'last_name' => 'Prueba',
            'gender' => 'M',
        ]);
        $student = Student::create(['profile_id' => $studentProfile->id]);
        Enrollment::create([
            'student_id' => $student->id,
            'class_group_id' => $ctx['group']->id,
            'academic_year_id' => $ctx['year']->id,
            'status' => EnrollmentStatus::Active,
        ]);
        Attendance::create([
            'student_id' => $student->id,
            'schedule_id' => $schedule->id,
            'school_class_id' => $ctx['schoolClass']->id,
            'academic_year_id' => $ctx['year']->id,
            'attendance_date' => '2026-09-18',
            'status' => 'present',
        ]);

        $user = User::factory()->create();
        $this->grant($user, ['import schedules', 'view all schedules']);
        Sanctum::actingAs($user);

        $this->deleteJson('/api/schedules/'.$schedule->id)
            ->assertStatus(422);
    }

    public function test_update_detects_group_conflict(): void
    {
        $ctx = $this->seedContext();
        $otherSubject = Subject::query()->firstOrCreate(
            ['code' => 'MATEMATICAS'],
            ['name' => 'Matemáticas', 'weekly_hours' => 5]
        );
        $otherClass = SchoolClass::create([
            'subject_id' => $otherSubject->id,
            'class_group_id' => $ctx['group']->id,
            'teacher_id' => $ctx['teacher']->id,
        ]);
        Schedule::create([
            'school_class_id' => $ctx['schoolClass']->id,
            'teacher_id' => $ctx['teacher']->id,
            'day' => 'Lunes',
            'start_time' => '07:00:00',
            'end_time' => '07:50:00',
            'schedule_type' => 'regular',
            'status' => 'published',
        ]);

        $user = User::factory()->create();
        $this->grant($user, ['import schedules', 'view all schedules']);
        Sanctum::actingAs($user);

        $this->postJson('/api/schedules', [
            'academic_year_id' => $ctx['year']->id,
            'class_group_id' => $ctx['group']->id,
            'subject_id' => $otherSubject->id,
            'school_class_id' => $otherClass->id,
            'teacher_id' => $ctx['teacher']->id,
            'day' => 'Lunes',
            'start_time' => '07:00:00',
            'end_time' => '07:50:00',
            'schedule_type' => 'regular',
            'status' => 'draft',
        ])->assertStatus(422);
    }

    public function test_assign_from_teacher_class_detects_teacher_conflict(): void
    {
        $ctx = $this->seedContext();
        $grade = GradeLevel::create(['name' => '2°']);
        $otherGroup = ClassGroup::create([
            'academic_year_id' => $ctx['year']->id,
            'grade_level_id' => $grade->id,
            'name' => 'B',
        ]);
        $otherSubject = Subject::query()->firstOrCreate(
            ['code' => 'HISTORIA'],
            ['name' => 'Historia', 'weekly_hours' => 3]
        );
        $otherClass = SchoolClass::create([
            'subject_id' => $otherSubject->id,
            'class_group_id' => $otherGroup->id,
            'teacher_id' => $ctx['teacher']->id,
        ]);

        Schedule::create([
            'school_class_id' => $ctx['schoolClass']->id,
            'teacher_id' => $ctx['teacher']->id,
            'day' => 'Martes',
            'start_time' => '08:40:00',
            'end_time' => '09:30:00',
            'schedule_type' => 'regular',
            'status' => 'draft',
        ]);

        $user = User::factory()->create();
        $this->grant($user, ['import schedules', 'view all schedules']);
        Sanctum::actingAs($user);

        $this->postJson('/api/schedules', [
            'academic_year_id' => $ctx['year']->id,
            'class_group_id' => $otherGroup->id,
            'school_class_id' => $otherClass->id,
            'subject_id' => $otherSubject->id,
            'teacher_id' => $ctx['teacher']->id,
            'day' => 'Martes',
            'start_time' => '08:40:00',
            'end_time' => '09:30:00',
            'schedule_type' => 'regular',
            'status' => 'draft',
        ])->assertStatus(422);

        $this->assertSame(1, Schedule::query()->where('teacher_id', $ctx['teacher']->id)->count());
        $this->assertDatabaseMissing('schedules', [
            'school_class_id' => $otherClass->id,
            'day' => 'Martes',
        ]);
    }

    public function test_create_from_school_class_requires_resolved_class(): void
    {
        $ctx = $this->seedContext();
        $user = User::factory()->create();
        $this->grant($user, ['import schedules', 'view all schedules']);
        Sanctum::actingAs($user);

        $ok = $this->postJson('/api/schedules', [
            'academic_year_id' => $ctx['year']->id,
            'school_class_id' => $ctx['schoolClass']->id,
            'teacher_id' => $ctx['teacher']->id,
            'day' => 'Jueves',
            'start_time' => '10:00:00',
            'end_time' => '10:50:00',
            'schedule_type' => 'regular',
            'status' => 'draft',
        ]);

        $ok->assertCreated()
            ->assertJsonPath('schedule.school_class_id', $ctx['schoolClass']->id);

        $this->assertNotNull($ok->json('schedule.school_class_id'));
    }

    /**
     * @param  list<string>  $names
     */
    private function grant(User $user, array $names): void
    {
        foreach ($names as $name) {
            Permission::findOrCreate($name, 'web');
        }
        $user->givePermissionTo($names);
    }

    /**
     * @return array{year: AcademicYear, group: ClassGroup, subject: Subject, teacher: Teacher, schoolClass: SchoolClass}
     */
    private function seedContext(): array
    {
        $year = AcademicYear::factory()->create(['is_active' => true]);
        $grade = GradeLevel::create(['name' => '1°']);
        $group = ClassGroup::create([
            'academic_year_id' => $year->id,
            'grade_level_id' => $grade->id,
            'name' => 'A',
        ]);
        $subject = Subject::query()->firstOrCreate(
            ['code' => 'ESPANOL'],
            ['name' => 'Español', 'weekly_hours' => 5]
        );
        $profile = Profile::create([
            'national_id' => strtoupper(fake()->unique()->bothify('????######H?????##')),
            'first_name' => 'Ada',
            'last_name' => 'Lovelace',
            'gender' => 'F',
        ]);
        $teacher = Teacher::create(['profile_id' => $profile->id, 'status' => 'active']);
        $schoolClass = SchoolClass::create([
            'subject_id' => $subject->id,
            'class_group_id' => $group->id,
            'teacher_id' => $teacher->id,
        ]);

        return compact('year', 'group', 'subject', 'teacher', 'schoolClass');
    }
}

<?php

namespace Tests\Feature\Schedules;

use App\Models\AcademicYear;
use App\Models\ClassGroup;
use App\Models\GradeLevel;
use App\Models\Profile;
use App\Models\Schedule;
use App\Models\SchoolClass;
use App\Models\Subject;
use App\Models\Teacher;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

class GroupClassesTest extends TestCase
{
    use RefreshDatabase;

    public function test_index_and_sync_assigns_subjects_and_teachers(): void
    {
        $ctx = $this->seedContext();
        $this->actingEditor();

        $this->getJson("/api/class-groups/{$ctx['group']->id}/classes")
            ->assertOk()
            ->assertJsonPath('data.class_group.id', $ctx['group']->id)
            ->assertJsonCount(0, 'data.classes')
            ->assertJsonFragment(['name' => 'Español']);

        $this->putJson("/api/class-groups/{$ctx['group']->id}/classes", [
            'classes' => [
                [
                    'subject_id' => $ctx['español']->id,
                    'teacher_id' => $ctx['teacher']->id,
                ],
                [
                    'subject_id' => $ctx['mate']->id,
                    'teacher_id' => null,
                ],
            ],
        ])
            ->assertOk()
            ->assertJsonCount(2, 'data.classes');

        $this->assertDatabaseHas('school_classes', [
            'class_group_id' => $ctx['group']->id,
            'subject_id' => $ctx['español']->id,
            'teacher_id' => $ctx['teacher']->id,
        ]);
        $this->assertDatabaseHas('school_classes', [
            'class_group_id' => $ctx['group']->id,
            'subject_id' => $ctx['mate']->id,
            'teacher_id' => null,
        ]);
    }

    public function test_sync_removes_unused_and_blocks_when_schedule_exists(): void
    {
        $ctx = $this->seedContext();
        $this->actingEditor();

        $keep = SchoolClass::create([
            'subject_id' => $ctx['español']->id,
            'class_group_id' => $ctx['group']->id,
            'teacher_id' => $ctx['teacher']->id,
        ]);
        $drop = SchoolClass::create([
            'subject_id' => $ctx['mate']->id,
            'class_group_id' => $ctx['group']->id,
        ]);
        $blocked = SchoolClass::create([
            'subject_id' => Subject::query()->firstOrCreate(
                ['code' => 'HISTORIA'],
                ['name' => 'Historia', 'weekly_hours' => 3]
            )->id,
            'class_group_id' => $ctx['group']->id,
        ]);
        Schedule::create([
            'school_class_id' => $blocked->id,
            'teacher_id' => $ctx['teacher']->id,
            'day' => 'Lunes',
            'start_time' => '07:00:00',
            'end_time' => '07:50:00',
            'schedule_type' => 'regular',
            'status' => 'draft',
        ]);

        $this->putJson("/api/class-groups/{$ctx['group']->id}/classes", [
            'classes' => [
                ['subject_id' => $keep->subject_id, 'teacher_id' => $ctx['teacher']->id],
            ],
        ])->assertStatus(422);

        $this->assertDatabaseHas('school_classes', ['id' => $drop->id]);
        $this->assertDatabaseHas('school_classes', ['id' => $blocked->id]);

        $this->putJson("/api/class-groups/{$ctx['group']->id}/classes", [
            'classes' => [
                ['subject_id' => $keep->subject_id, 'teacher_id' => $ctx['teacher']->id],
                ['subject_id' => $blocked->subject_id, 'teacher_id' => $ctx['teacher']->id],
            ],
        ])->assertOk();

        $this->assertDatabaseMissing('school_classes', ['id' => $drop->id]);
        $this->assertDatabaseHas('school_classes', ['id' => $blocked->id]);
    }

    private function actingEditor(): User
    {
        $user = User::factory()->create();
        foreach (['import schedules', 'view all schedules'] as $permission) {
            Permission::findOrCreate($permission, 'web');
        }
        $user->givePermissionTo(['import schedules', 'view all schedules']);
        Sanctum::actingAs($user);

        return $user;
    }

    /**
     * @return array{
     *   year: AcademicYear,
     *   group: ClassGroup,
     *   español: Subject,
     *   mate: Subject,
     *   teacher: Teacher
     * }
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
        $español = Subject::query()->firstOrCreate(
            ['code' => 'ESPANOL'],
            ['name' => 'Español', 'weekly_hours' => 5]
        );
        $mate = Subject::query()->firstOrCreate(
            ['code' => 'MATEMATICAS'],
            ['name' => 'Matemáticas', 'weekly_hours' => 5]
        );
        $profile = Profile::create([
            'national_id' => strtoupper(fake()->unique()->bothify('????######H?????##')),
            'first_name' => 'Ada',
            'last_name' => 'Lovelace',
            'gender' => 'F',
        ]);
        $teacher = Teacher::create(['profile_id' => $profile->id, 'status' => 'active']);

        return compact('year', 'group', 'español', 'mate', 'teacher');
    }
}

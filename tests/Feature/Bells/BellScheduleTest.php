<?php

namespace Tests\Feature\Bells;

use App\Models\AcademicYear;
use App\Models\BellAudioFile;
use App\Models\BellSchedule;
use App\Models\ClassGroup;
use App\Models\GradeLevel;
use App\Models\Profile;
use App\Models\Schedule;
use App\Models\SchoolClass;
use App\Models\Subject;
use App\Models\Teacher;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

class BellScheduleTest extends TestCase
{
    use RefreshDatabase;

    public function test_suggest_uses_published_end_times_and_first_start(): void
    {
        $ctx = $this->seedContext();
        $this->makeSlot($ctx, '07:00:00', '07:50:00', 'published');
        $this->makeSlot($ctx, '07:50:00', '08:40:00', 'published');
        $this->makeSlot($ctx, '08:40:00', '09:30:00', 'draft');

        $user = User::factory()->create();
        $this->grant($user, ['manage bell schedule']);
        Sanctum::actingAs($user);

        $res = $this->postJson('/api/bell-schedules/suggest');
        $res->assertOk();
        $times = collect($res->json('data.events'))->pluck('time')->all();
        $kinds = collect($res->json('data.events'))->pluck('kind')->all();

        $this->assertContains('07:00:00', $times);
        $this->assertContains('07:50:00', $times);
        $this->assertContains('08:40:00', $times);
        $this->assertNotContains('09:30:00', $times);
        $this->assertSame('entrance', $kinds[0]);
        $this->assertContains('period_end', $kinds);
    }

    public function test_guest_cannot_view_or_run_kiosk(): void
    {
        $this->getJson('/api/bell-schedules')->assertUnauthorized();
        $this->getJson('/api/bell-kiosk/today')->assertUnauthorized();
    }

    public function test_kiosk_permission_can_read_today_but_not_manage(): void
    {
        $user = User::factory()->create();
        $this->grant($user, ['run bell kiosk']);
        Sanctum::actingAs($user);

        $this->getJson('/api/bell-kiosk/today')->assertOk()
            ->assertJsonStructure(['data' => ['server_now', 'timezone', 'events']]);

        $this->putJson('/api/bell-schedules', [
            'events' => [
                ['time' => '07:50:00', 'kind' => 'period_end', 'enabled' => true],
            ],
        ])->assertForbidden();
    }

    public function test_manage_saves_events_and_kiosk_lists_enabled_only(): void
    {
        $user = User::factory()->create();
        $this->grant($user, ['manage bell schedule', 'run bell kiosk']);
        Sanctum::actingAs($user);

        $this->putJson('/api/bell-schedules', [
            'is_active' => true,
            'default_play_duration_seconds' => 20,
            'events' => [
                ['time' => '07:50:00', 'kind' => 'period_end', 'label' => '1a', 'enabled' => true, 'play_duration_seconds' => 15],
                ['time' => '08:40:00', 'kind' => 'period_end', 'label' => '2a', 'enabled' => false],
            ],
        ])->assertOk()
            ->assertJsonPath('data.events.0.time', '07:50:00')
            ->assertJsonPath('data.default_play_duration_seconds', 20)
            ->assertJsonPath('data.events.0.play_duration_seconds', 15);

        $this->assertSame(2, BellSchedule::query()->first()?->events()->count());

        $today = $this->getJson('/api/bell-kiosk/today');
        $today->assertOk();
        $this->assertCount(1, $today->json('data.events'));
        $this->assertSame('07:50:00', $today->json('data.events.0.time'));
        $this->assertSame(20, $today->json('data.default_play_duration_seconds'));
        $this->assertSame(15, $today->json('data.events.0.play_duration_seconds'));
    }

    public function test_suggest_without_active_year_notifies(): void
    {
        AcademicYear::factory()->create(['is_active' => false]);
        $user = User::factory()->create();
        $this->grant($user, ['manage bell schedule']);
        Sanctum::actingAs($user);

        $this->postJson('/api/bell-schedules/suggest')
            ->assertStatus(422)
            ->assertJsonPath('message', 'No hay ciclos activos.');
    }

    public function test_upload_and_stream_audio(): void
    {
        Storage::fake('private');
        $user = User::factory()->create();
        $this->grant($user, ['manage bell schedule', 'run bell kiosk']);
        Sanctum::actingAs($user);

        $file = UploadedFile::fake()->create('campana.mp3', 20, 'audio/mpeg');
        $store = $this->post('/api/bell-audio', [
            'name' => 'Campana',
            'file' => $file,
        ], ['Accept' => 'application/json']);

        $store->assertCreated()->assertJsonPath('data.name', 'Campana');
        $id = $store->json('data.id');
        $this->assertNotNull(BellAudioFile::query()->find($id));

        $this->get('/api/bell-audio/'.$id.'/stream')->assertOk();
    }

    public function test_manage_can_delete_audio_and_kiosk_cannot(): void
    {
        Storage::fake('private');
        $manager = User::factory()->create();
        $this->grant($manager, ['manage bell schedule']);
        Sanctum::actingAs($manager);

        $file = UploadedFile::fake()->create('campana.mp3', 20, 'audio/mpeg');
        $store = $this->post('/api/bell-audio', [
            'name' => 'Campana',
            'file' => $file,
        ], ['Accept' => 'application/json']);
        $store->assertCreated();
        $id = (int) $store->json('data.id');
        $path = BellAudioFile::query()->findOrFail($id)->storage_path;
        $this->assertTrue(Storage::disk('private')->exists($path));

        $kiosk = User::factory()->create();
        $this->grant($kiosk, ['run bell kiosk']);
        Sanctum::actingAs($kiosk);
        $this->deleteJson('/api/bell-audio/'.$id)->assertForbidden();

        Sanctum::actingAs($manager);
        $this->deleteJson('/api/bell-audio/'.$id)->assertOk();
        $this->assertNull(BellAudioFile::query()->find($id));
        $this->assertFalse(Storage::disk('private')->exists($path));
    }

    public function test_upload_rejects_non_audio_extension(): void
    {
        Storage::fake('private');
        $user = User::factory()->create();
        $this->grant($user, ['manage bell schedule']);
        Sanctum::actingAs($user);

        $file = UploadedFile::fake()->create('nota.txt', 20, 'text/plain');
        $this->post('/api/bell-audio', [
            'name' => 'Nota',
            'file' => $file,
        ], ['Accept' => 'application/json'])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['file']);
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
     * @return array{year: AcademicYear, group: ClassGroup, schoolClass: SchoolClass}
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

        return compact('year', 'group', 'schoolClass');
    }

    /**
     * @param  array{schoolClass: SchoolClass}  $ctx
     */
    private function makeSlot(array $ctx, string $start, string $end, string $status): void
    {
        Schedule::create([
            'school_class_id' => $ctx['schoolClass']->id,
            'day' => 'Lunes',
            'start_time' => $start,
            'end_time' => $end,
            'schedule_type' => 'regular',
            'status' => $status,
        ]);
    }
}

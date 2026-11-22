<?php

namespace Tests\Feature\Schedules;

use App\Models\Subject;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

class SubjectCatalogTest extends TestCase
{
    use RefreshDatabase;

    public function test_importer_can_list_and_update_subject_hours_and_aliases(): void
    {
        $user = User::factory()->create();
        Permission::findOrCreate('import schedules', 'web');
        $user->givePermissionTo('import schedules');
        Sanctum::actingAs($user);

        $subject = Subject::query()->create([
            'name' => 'Historia',
            'weekly_hours' => null,
            'aliases' => null,
        ]);

        $this->getJson('/api/subjects')
            ->assertOk()
            ->assertJsonFragment(['name' => 'Historia']);

        $this->patchJson('/api/subjects/'.$subject->id, [
            'name' => 'Historia',
            'weekly_hours' => 3,
            'aliases' => ['Hist.', 'HISTORIA'],
        ])
            ->assertOk()
            ->assertJsonPath('data.weekly_hours', 3)
            ->assertJsonPath('data.aliases.0', 'Hist.');

        $this->assertSame(3, $subject->fresh()->weekly_hours);
        $this->assertSame(['Hist.', 'HISTORIA'], $subject->fresh()->aliases);
    }

    public function test_cannot_delete_tecnologia(): void
    {
        $user = User::factory()->create();
        Permission::findOrCreate('import schedules', 'web');
        $user->givePermissionTo('import schedules');
        Sanctum::actingAs($user);

        $tech = Subject::query()->firstOrCreate(
            ['code' => 'TECNOLOGIA'],
            ['name' => 'Tecnología']
        );

        $this->deleteJson('/api/subjects/'.$tech->id)
            ->assertStatus(422);
    }
}

<?php

namespace App\Services\Bells;

use App\Enums\BellEventKind;
use App\Models\AcademicYear;
use App\Models\BellAudioFile;
use App\Models\BellSchedule;
use App\Models\BellScheduleEvent;
use App\Services\AttendanceRulesService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Http\UploadedFile;

class BellScheduleService
{
    public function __construct(
        private readonly BellScheduleSuggestService $suggest,
        private readonly AttendanceRulesService $attendanceRules,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function payload(): array
    {
        $schedule = BellSchedule::query()->with(['events'])->orderBy('id')->first();

        return $this->serializeSchedule($schedule);
    }

    /**
     * @param  array{is_active?: bool, default_audio_id?: int|null, default_play_duration_seconds?: int, events?: list<array<string, mixed>>}  $data
     * @return array<string, mixed>
     */
    public function save(array $data): array
    {
        return DB::transaction(function () use ($data) {
            $schedule = BellSchedule::query()->orderBy('id')->first();
            if (! $schedule) {
                $schedule = BellSchedule::query()->create([
                    'is_active' => true,
                    'default_play_duration_seconds' => 20,
                ]);
            }

            $schedule->is_active = (bool) ($data['is_active'] ?? $schedule->is_active);
            if (array_key_exists('default_audio_id', $data)) {
                $schedule->default_audio_id = $data['default_audio_id'];
            }
            if (array_key_exists('default_play_duration_seconds', $data)) {
                $schedule->default_play_duration_seconds = (int) $data['default_play_duration_seconds'];
            }
            $schedule->save();

            $events = $data['events'] ?? null;
            if (is_array($events)) {
                $keepIds = [];
                foreach (array_values($events) as $index => $row) {
                    $id = isset($row['id']) ? (int) $row['id'] : 0;
                    $event = $id > 0
                        ? $schedule->events()->whereKey($id)->first()
                        : null;
                    if (! $event) {
                        $event = new BellScheduleEvent(['bell_schedule_id' => $schedule->id]);
                    }

                    $event->time = $this->normalizeTime((string) ($row['time'] ?? ''));
                    $event->kind = BellEventKind::from((string) ($row['kind'] ?? BellEventKind::PeriodEnd->value));
                    $event->label = isset($row['label']) ? (string) $row['label'] : null;
                    $event->audio_id = $row['audio_id'] ?? null;
                    $event->play_duration_seconds = array_key_exists('play_duration_seconds', $row) && $row['play_duration_seconds'] !== null && $row['play_duration_seconds'] !== ''
                        ? (int) $row['play_duration_seconds']
                        : null;
                    $event->enabled = array_key_exists('enabled', $row) ? (bool) $row['enabled'] : true;
                    $event->sort_order = $index;
                    $event->save();
                    $keepIds[] = $event->id;
                }
                $schedule->events()->whereNotIn('id', $keepIds)->delete();
            }

            return $this->payload();
        });
    }

    /**
     * @return array<string, mixed>
     */
    public function suggest(AcademicYear $year): array
    {
        return [
            'academic_year_id' => $year->id,
            'events' => $this->suggest->suggest($year),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function kioskToday(): array
    {
        $schedule = BellSchedule::query()
            ->with(['events' => fn ($q) => $q->where('enabled', true)])
            ->orderBy('id')
            ->first();

        $timezone = $this->attendanceRules->timezone();
        $now = now($timezone);

        return [
            'timezone' => $timezone,
            'server_now' => $now->toIso8601String(),
            'default_audio_id' => $schedule?->default_audio_id,
            'default_play_duration_seconds' => $schedule?->default_play_duration_seconds ?? 20,
            'is_active' => $schedule ? (bool) $schedule->is_active : true,
            'events' => $schedule
                ? $schedule->events->map(fn (BellScheduleEvent $event) => $this->serializeEvent($event))->values()->all()
                : [],
        ];
    }

    public function storeAudio(UploadedFile $file, string $name, int $userId): BellAudioFile
    {
        $path = $file->store('bells', 'private');

        return BellAudioFile::query()->create([
            'name' => $name !== '' ? $name : pathinfo($file->getClientOriginalName(), PATHINFO_FILENAME),
            'storage_path' => $path,
            'mime' => $file->getMimeType() ?: 'audio/mpeg',
            'uploaded_by' => $userId,
        ]);
    }

    public function audioAbsolutePath(BellAudioFile $audio): ?string
    {
        if (! Storage::disk('private')->exists($audio->storage_path)) {
            return null;
        }

        return Storage::disk('private')->path($audio->storage_path);
    }

    public function deleteAudio(BellAudioFile $audio): void
    {
        if ($audio->storage_path !== '' && Storage::disk('private')->exists($audio->storage_path)) {
            Storage::disk('private')->delete($audio->storage_path);
        }

        $audio->delete();
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function listAudio(): array
    {
        return BellAudioFile::query()
            ->orderByDesc('id')
            ->get()
            ->map(fn (BellAudioFile $audio) => $this->serializeAudio($audio))
            ->all();
    }

    /**
     * @return array<string, mixed>
     */
    public function serializeAudio(BellAudioFile $audio): array
    {
        return [
            'id' => $audio->id,
            'name' => $audio->name,
            'mime' => $audio->mime,
            'duration_ms' => $audio->duration_ms,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function serializeSchedule(?BellSchedule $schedule): array
    {
        return [
            'id' => $schedule?->id,
            'is_active' => $schedule ? (bool) $schedule->is_active : true,
            'default_audio_id' => $schedule?->default_audio_id,
            'default_play_duration_seconds' => $schedule?->default_play_duration_seconds ?? 20,
            'events' => $schedule
                ? $schedule->events->map(fn (BellScheduleEvent $event) => $this->serializeEvent($event))->values()->all()
                : [],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function serializeEvent(BellScheduleEvent $event): array
    {
        $kind = $event->kind instanceof BellEventKind ? $event->kind->value : (string) $event->kind;

        return [
            'id' => $event->id,
            'time' => $event->timeHms(),
            'kind' => $kind,
            'label' => $event->label,
            'audio_id' => $event->audio_id,
            'play_duration_seconds' => $event->play_duration_seconds,
            'enabled' => (bool) $event->enabled,
            'sort_order' => (int) $event->sort_order,
        ];
    }

    private function normalizeTime(string $time): string
    {
        if (preg_match('/^(\d{2}:\d{2}:\d{2})/', $time, $m)) {
            return $m[1];
        }
        if (preg_match('/^(\d{1,2}):(\d{2})/', $time, $m)) {
            return sprintf('%02d:%02d:00', (int) $m[1], (int) $m[2]);
        }

        return $time;
    }
}

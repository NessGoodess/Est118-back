<?php

namespace App\Http\Requests\Bells;

use App\Enums\BellEventKind;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateBellScheduleRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('manage bell schedule') ?? false;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'is_active' => ['sometimes', 'boolean'],
            'default_audio_id' => ['nullable', 'integer', 'exists:bell_audio_files,id'],
            'default_play_duration_seconds' => ['sometimes', 'integer', 'min:0', 'max:300'],
            'events' => ['required', 'array'],
            'events.*.id' => ['nullable', 'integer', 'exists:bell_schedule_events,id'],
            'events.*.time' => ['required', 'date_format:H:i:s'],
            'events.*.kind' => ['required', Rule::in(BellEventKind::values())],
            'events.*.label' => ['nullable', 'string', 'max:120'],
            'events.*.audio_id' => ['nullable', 'integer', 'exists:bell_audio_files,id'],
            'events.*.play_duration_seconds' => ['nullable', 'integer', 'min:0', 'max:300'],
            'events.*.enabled' => ['sometimes', 'boolean'],
        ];
    }

    public function withValidator($validator): void
    {
        $validator->after(function ($validator) {
            $times = collect($this->input('events', []))->pluck('time')->filter();
            if ($times->count() !== $times->unique()->count()) {
                $validator->errors()->add('events', 'Cada marca de hora debe ser única.');
            }
        });
    }

    protected function prepareForValidation(): void
    {
        $events = $this->input('events');
        if (! is_array($events)) {
            return;
        }

        $normalized = [];
        foreach ($events as $row) {
            if (! is_array($row)) {
                $normalized[] = $row;

                continue;
            }
            if (isset($row['time']) && is_string($row['time']) && preg_match('/^\d{1,2}:\d{2}$/', $row['time'])) {
                [$h, $m] = explode(':', $row['time']);
                $row['time'] = sprintf('%02d:%02d:00', (int) $h, (int) $m);
            }
            $normalized[] = $row;
        }

        $this->merge(['events' => $normalized]);
    }
}

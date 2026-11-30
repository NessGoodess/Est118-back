<?php

namespace App\Models;

use App\Enums\BellEventKind;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class BellScheduleEvent extends Model
{
    protected $fillable = [
        'bell_schedule_id',
        'time',
        'kind',
        'label',
        'audio_id',
        'play_duration_seconds',
        'sort_order',
        'enabled',
    ];

    protected function casts(): array
    {
        return [
            'kind' => BellEventKind::class,
            'enabled' => 'boolean',
            'sort_order' => 'integer',
            'play_duration_seconds' => 'integer',
        ];
    }

    public function schedule(): BelongsTo
    {
        return $this->belongsTo(BellSchedule::class, 'bell_schedule_id');
    }

    public function audio(): BelongsTo
    {
        return $this->belongsTo(BellAudioFile::class, 'audio_id');
    }

    public function timeHms(): string
    {
        $raw = (string) $this->time;
        if (preg_match('/^(\d{2}:\d{2}:\d{2})/', $raw, $m)) {
            return $m[1];
        }
        if (preg_match('/^(\d{1,2}):(\d{2})$/', $raw, $m)) {
            return sprintf('%02d:%02d:00', (int) $m[1], (int) $m[2]);
        }

        return $raw;
    }
}

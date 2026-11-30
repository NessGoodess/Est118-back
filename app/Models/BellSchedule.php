<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class BellSchedule extends Model
{
    protected $fillable = [
        'is_active',
        'default_audio_id',
        'default_play_duration_seconds',
    ];

    protected function casts(): array
    {
        return [
            'is_active' => 'boolean',
            'default_play_duration_seconds' => 'integer',
        ];
    }

    public static function current(): ?self
    {
        return static::query()->orderBy('id')->first();
    }

    public function defaultAudio(): BelongsTo
    {
        return $this->belongsTo(BellAudioFile::class, 'default_audio_id');
    }

    public function events(): HasMany
    {
        return $this->hasMany(BellScheduleEvent::class)->orderBy('sort_order')->orderBy('time');
    }
}

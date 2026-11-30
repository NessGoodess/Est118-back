<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class BellAudioFile extends Model
{
    protected $fillable = [
        'name',
        'storage_path',
        'mime',
        'duration_ms',
        'uploaded_by',
    ];

    protected function casts(): array
    {
        return [
            'duration_ms' => 'integer',
        ];
    }

    public function uploader(): BelongsTo
    {
        return $this->belongsTo(User::class, 'uploaded_by');
    }

    public function schedulesAsDefault(): HasMany
    {
        return $this->hasMany(BellSchedule::class, 'default_audio_id');
    }

    public function events(): HasMany
    {
        return $this->hasMany(BellScheduleEvent::class, 'audio_id');
    }
}

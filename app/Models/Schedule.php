<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Schedule extends Model
{
    /** @use HasFactory<\Database\Factories\ScheduleFactory> */
    use HasFactory;
    protected $fillable = [
        'school_class_id',
        'workshop_id',
        'classroom_id',
        'teacher_id',
        'day',
        'start_time',
        'end_time',
        'schedule_type',
        'status',
    ];

    public function isPublished(): bool
    {
        return ($this->status ?? 'published') === 'published';
    }

    public function isDraft(): bool
    {
        return ($this->status ?? 'published') === 'draft';
    }

    /**
     * Get the schoolClass that owns the Schedules
     *
     * @return \Illuminate\Database\Eloquent\Relations\BelongsTo
     */
    public function schoolClass(): BelongsTo
    {
        return $this->belongsTo(SchoolClass::class, 'school_class_id');
    }

    /**
     * Get the classroom that owns the Schedule
     *
     * @return \Illuminate\Database\Eloquent\Relations\BelongsTo
     */
    public function classroom(): BelongsTo
    {
        return $this->belongsTo(Classroom::class);
    }

    /**
     * Get the workshop that owns the Schedule
     *
     * @return \Illuminate\Database\Eloquent\Relations\BelongsTo
     */
    public function workshop(): BelongsTo
    {
        return $this->belongsTo(Workshop::class);
    }

    public function teacher(): BelongsTo
    {
        return $this->belongsTo(Teacher::class);
    }

    public function attendances(): HasMany
    {
        return $this->hasMany(Attendance::class);
    }

    /**
     * The roles that belong to the Schedule
     *
     * @return \Illuminate\Database\Eloquent\Relations\BelongsToMany
     */

    public function specialStudents(): BelongsToMany
    {
        return $this->belongsToMany(
            Student::class,
            'class_students'
        )->withPivot('status')
            ->withTimestamps();
    }

    /**
     * Get all of the comments for the Schedule
     *
     * @return \Illuminate\Database\Eloquent\Relations\HasMany
     */
    public function classStudentEntries(): HasMany
    {
        return $this->hasMany(ClassStudent::class);
    }
}

<?php

namespace App\Policies;

use App\Models\Schedule;
use App\Models\User;

class SchedulePolicy
{
    public function viewAny(User $user): bool
    {
        return $user->can('view attendance')
            || $user->can('view own schedules')
            || $user->can('view group schedules')
            || $user->can('view all schedules')
            || $user->can('import schedules');
    }

    public function view(User $user, Schedule $schedule): bool
    {
        if ($user->can('view all schedules') || $user->can('view group schedules')) {
            return true;
        }

        return $user->can('view own schedules') && $user->ownsSchedule($schedule);
    }

    public function create(User $user): bool
    {
        return $user->can('view all schedules') || $user->can('import schedules');
    }

    public function import(User $user): bool
    {
        return $user->can('import schedules');
    }

    public function update(User $user, Schedule $schedule): bool
    {
        return $user->can('view all schedules') || $user->can('import schedules');
    }

    public function delete(User $user, Schedule $schedule): bool
    {
        return $user->can('view all schedules') || $user->can('import schedules');
    }

    public function publish(User $user): bool
    {
        return $user->can('view all schedules') || $user->can('import schedules');
    }

    public function restore(User $user, Schedule $schedule): bool
    {
        return $user->can('view all schedules');
    }

    public function forceDelete(User $user, Schedule $schedule): bool
    {
        return $user->can('view all schedules');
    }
}

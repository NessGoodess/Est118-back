<?php

namespace App\Policies;

use App\Models\BellSchedule;
use App\Models\User;

class BellSchedulePolicy
{
    public function viewAny(User $user): bool
    {
        return $this->canView($user);
    }

    public function view(User $user, BellSchedule $bellSchedule): bool
    {
        return $this->canView($user);
    }

    public function update(User $user, BellSchedule $bellSchedule): bool
    {
        return $user->can('manage bell schedule');
    }

    public function create(User $user): bool
    {
        return $user->can('manage bell schedule');
    }

    public function manage(User $user): bool
    {
        return $user->can('manage bell schedule');
    }

    public function runKiosk(User $user): bool
    {
        return $user->can('run bell kiosk')
            || $user->can('view bell schedule')
            || $user->can('manage bell schedule');
    }

    public function streamAudio(User $user): bool
    {
        return $this->runKiosk($user);
    }

    private function canView(User $user): bool
    {
        return $user->can('view bell schedule')
            || $user->can('manage bell schedule')
            || $user->can('run bell kiosk');
    }
}

<?php

namespace App\Policies;

use App\Models\BellAudioFile;
use App\Models\User;

class BellAudioFilePolicy
{
    public function viewAny(User $user): bool
    {
        return $user->can('view bell schedule')
            || $user->can('manage bell schedule')
            || $user->can('run bell kiosk');
    }

    public function view(User $user, BellAudioFile $bellAudioFile): bool
    {
        return $this->viewAny($user);
    }

    public function create(User $user): bool
    {
        return $user->can('manage bell schedule');
    }

    public function delete(User $user, BellAudioFile $bellAudioFile): bool
    {
        return $user->can('manage bell schedule');
    }

    public function stream(User $user, BellAudioFile $bellAudioFile): bool
    {
        return $this->viewAny($user);
    }
}

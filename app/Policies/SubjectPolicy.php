<?php

namespace App\Policies;

use App\Models\Subject;
use App\Models\User;

class SubjectPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->can('import schedules')
            || $user->can('view all schedules')
            || $user->can('view academic years');
    }

    public function view(User $user, Subject $subject): bool
    {
        return $this->viewAny($user);
    }

    public function create(User $user): bool
    {
        return $user->can('import schedules');
    }

    public function update(User $user, Subject $subject): bool
    {
        return $user->can('import schedules');
    }

    public function delete(User $user, Subject $subject): bool
    {
        return $user->can('import schedules');
    }
}

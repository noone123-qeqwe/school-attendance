<?php

namespace App\Policies;

use App\Models\Subject;
use App\Models\User;
use Illuminate\Auth\Access\Response;

class SubjectPolicy
{
    /**
     * Perform pre-authorization checks.
     */
    public function before(User $user, string $ability): bool|null
    {
        if ($ability === 'view' && $user->isAdmin() && $user->isActive()) {
            return true;
        }
        if ($user->canMutateAsAdmin()) {
            return true;
        }
        return null;
    }

    /**
     * Determine whether the user can view the model.
     */
    public function view(User $user, Subject $subject): bool
    {
        return (int) $user->id === (int) $subject->instructor_id;
    }

    /**
     * Determine whether the user can update the model.
     */
    public function update(User $user, Subject $subject): bool
    {
        return (int) $user->id === (int) $subject->instructor_id;
    }

    /**
     * Determine whether the user can manage the model.
     */
    public function manage(User $user, Subject $subject): bool
    {
        return (int) $user->id === (int) $subject->instructor_id;
    }
}

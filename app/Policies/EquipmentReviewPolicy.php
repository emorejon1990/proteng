<?php

namespace App\Policies;

use App\Models\EquipmentReview;
use App\Models\User;

class EquipmentReviewPolicy
{
    public function viewAny(User $user): bool
    {
        return ! $user->hasRole('Customer') && $user->hasRole(['Admin', 'Manager', 'Worker']);
    }

    public function create(User $user): bool
    {
        return $this->viewAny($user);
    }

    public function supervise(User $user): bool
    {
        return $this->viewAny($user) && $user->hasRole(['Admin', 'Manager']);
    }

    public function view(User $user, EquipmentReview $review): bool
    {
        return $this->viewAny($user) && ($this->supervise($user) || (int) $review->technician_id === $user->id);
    }

    public function update(User $user, EquipmentReview $review): bool
    {
        return $this->view($user, $review) && ! $review->closed_at;
    }
}

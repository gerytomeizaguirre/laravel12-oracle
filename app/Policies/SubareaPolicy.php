<?php

namespace App\Policies;

use App\Models\Subarea;
use App\Models\User;

class SubareaPolicy
{
    public function view(User $actor, Subarea $subarea): bool
    {
        return $actor->can('view', $subarea->proceso);
    }

    public function update(User $actor, Subarea $subarea): bool
    {
        return $actor->can('update', $subarea->proceso);
    }
}

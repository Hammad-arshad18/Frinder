<?php

namespace App\Policies;

use App\Models\MatchRecord;
use App\Models\User;

class MatchRecordPolicy
{
    public function delete(User $user, MatchRecord $match): bool
    {
        return $match->involves($user->id);
    }
}

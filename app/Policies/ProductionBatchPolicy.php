<?php

namespace App\Policies;

use App\Enums\Permission;
use App\Models\User;

/**
 * Who sees what was baked. The bakery owner passes every check before
 * these run (see AppServiceProvider).
 *
 * Whoever records production and whoever verifies it both see the day's
 * production: the first to know how their bread came out, the second to
 * follow what is still waiting.
 */
class ProductionBatchPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->can(Permission::RecordProduction->value) || $user->can(Permission::VerifyProduction->value);
    }
}

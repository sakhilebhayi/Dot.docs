<?php

namespace App\Support;

use App\Models\User;

/**
 * Who sees and reaches the API tokens page (R-81, owner decision 6): tokens are a developer tool, so they are for
 * the people who run the workspace, not a menu item for everyone. A person who already holds a token keeps the
 * page so they can always revoke it.
 */
final class ApiTokenAccess
{
    public static function allows(?User $user): bool
    {
        if ($user === null) {
            return false;
        }

        $team = $user->currentTeam;

        if ($team !== null && ($user->ownsTeam($team) || $user->hasTeamRole($team, 'admin'))) {
            return true;
        }

        return $user->tokens()->exists();
    }
}

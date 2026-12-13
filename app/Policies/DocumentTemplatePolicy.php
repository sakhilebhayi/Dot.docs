<?php

namespace App\Policies;

use App\Models\DocumentTemplate;
use App\Models\Team;
use App\Models\User;

/**
 * Who may change a template (connected template library T5). Built-in templates are the InfoDot library's: nobody
 * here edits or deletes them, and a company that wants its own version copies one. A company's template is managed by
 * its author and by the company's owner and admins, the same people who may delete the company's documents. A personal
 * template (no company) is its author's alone. Making a company copy of a built-in is for the people who may write the
 * company's documents: its owner, admins and editors.
 */
class DocumentTemplatePolicy
{
    /** Rename, describe, recategorise or delete. */
    public function manage(User $user, DocumentTemplate $template): bool
    {
        if ($template->is_global) {
            return false;
        }

        if ($template->team_id === null) {
            return $template->created_by === $user->id;
        }

        $team = $template->team;
        if (! $team instanceof Team || ! $user->belongsToTeam($team)) {
            return false;
        }

        return $template->created_by === $user->id || $this->roleOn($user, $team) === 'admin';
    }

    /** Copy a built-in template into $team, as that company's own. */
    public function copyInto(User $user, DocumentTemplate $template, Team $team): bool
    {
        return $template->is_global
            && $template->status !== DocumentTemplate::RETIRED
            && $user->belongsToTeam($team)
            && in_array($this->roleOn($user, $team), ['admin', 'editor'], true);
    }

    /** 'admin' for the team's owner (Jetstream calls it 'owner'), the member's own role key otherwise. */
    private function roleOn(User $user, Team $team): ?string
    {
        return $user->ownsTeam($team) ? 'admin' : $user->teamRole($team)?->key;
    }
}

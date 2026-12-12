<?php

namespace App\Services\InfoDot;

use App\Models\Comment;
use App\Models\Document;
use App\Models\Team;
use App\Models\User;
use App\Search\CompanyDocuments;
use Dot\Connect\Contracts\SummaryProvider;
use Dot\Connect\Jwt\Pass;
use Illuminate\Database\Eloquent\Builder;

/**
 * GET /api/connect/v1/summary in Dot.docs (R-81): counts of a business's documents for a person in it, so Dot.Brains can
 * say "three documents are still drafts" without reading one. Totals only: no title, no text, no name. The documents are
 * the business's own (the same rule as the documents list, CompanyDocuments::scope). Only for a person in the business; a
 * platform acting as itself gets nothing.
 */
class DocsSummary implements SummaryProvider
{
    public function summary(string $companyUuid, Pass $pass): ?array
    {
        if (! $pass->isForPerson() || $pass->companyUuid !== $companyUuid) {
            return null;
        }

        $team = Team::where('infodot_team_uuid', $companyUuid)->first();
        $person = User::where('infodot_user_uuid', $pass->personUuid)->first();

        if ($team === null || $person === null || ! $person->belongsToTeam($team)) {
            return null;
        }

        $documents = fn (): Builder => CompanyDocuments::scope(Document::query(), $team->id, $person->id);

        return [
            'documents' => $documents()->count(),
            'documents_final' => $documents()->where('review_state', 'final')->count(),
            'documents_not_final_yet' => $documents()->where(fn (Builder $q) => $q->whereNull('review_state')->orWhere('review_state', '!=', 'final'))->count(),
            'documents_changed_in_the_last_30_days' => $documents()->where('updated_at', '>=', now()->subDays(30))->count(),
            'open_comments' => Comment::query()->whereIn('document_id', $documents()->select('id'))->whereNull('resolved_at')->count(),
        ];
    }
}

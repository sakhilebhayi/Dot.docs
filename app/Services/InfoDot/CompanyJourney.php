<?php

namespace App\Services\InfoDot;

use App\Models\Team;
use App\Models\User;
use Dot\Connect\Exceptions\ConnectUnavailable;
use Dot\Connect\Hub\PersonContext;

/**
 * Where a business is on its InfoDot journey (connected template library, owner decision 13 December 2026): the stage,
 * Start, Manage or Grow, and the level the business desk shows. The gallery puts the built-in templates for that stage
 * first, with the reason.
 *
 * Read from the same person context as the company card (InfoDot's profile.journey), on the same terms: Connect on, the
 * account and team linked, and InfoDot saying the person may use the company here. Anything else, an unknown stage, or
 * InfoDot out of reach: null, and the gallery shows no row.
 */
class CompanyJourney
{
    /** @var array<string, string> stage => what it is about, InfoDot's own words */
    public const STAGES = [
        'start' => 'From an idea to a business that trades.',
        'manage' => 'Running the business well every day.',
        'grow' => 'Growing, protecting and handing on the business.',
    ];

    public function __construct(private PersonContext $context) {}

    /** @return array{stage: string, stage_name: string, level: int|null, level_name: string|null}|null */
    public function for(User $user, Team $team): ?array
    {
        $ids = CompanyCard::ids($user, $team);

        if ($ids === null) {
            return null;
        }

        try {
            $company = $this->context->company($ids[0], $ids[1]);
        } catch (ConnectUnavailable) {
            return null;
        }

        if (! is_array($company) || ($company['access']['allowed'] ?? false) !== true) {
            return null;
        }

        $journey = $company['profile']['journey'] ?? null;
        $stage = is_array($journey) ? ($journey['stage'] ?? null) : null;

        if (! is_string($stage) || ! isset(self::STAGES[$stage])) {
            return null;
        }

        $level = $journey['level'] ?? null;
        $levelName = $journey['level_name'] ?? null;

        return [
            'stage' => $stage,
            'stage_name' => ucfirst($stage),
            'level' => is_int($level) && $level >= 1 && $level <= 6 ? $level : null,
            'level_name' => is_string($levelName) && trim($levelName) !== '' ? mb_substr(trim($levelName), 0, 80) : null,
        ];
    }
}

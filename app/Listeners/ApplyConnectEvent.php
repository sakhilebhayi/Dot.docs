<?php

namespace App\Listeners;

use App\Actions\Ecosystem\FollowInfoDotContext;
use App\Models\Team;
use App\Models\User;
use Dot\Connect\Events\ConnectEventReceived;

/**
 * A change InfoDot has just told Dot.docs about (R-81).
 *
 * Anything about a person known here (added, removed, another role): the package has already dropped what it held for
 * them, so InfoDot is asked now and the answer is applied as it is during a session (FollowInfoDotContext, and through
 * it the sign-in sync). The event is the prompt, never the authority: nobody gains or loses a company on an event
 * alone. If InfoDot cannot be asked this fails, and InfoDot sends the event again later. A person InfoDot has
 * suspended is not touched here: their next request signs them out. A company's new name is taken as it is.
 *
 * A closed company changes nothing here by itself: its documents stay with the company, and each person leaves as
 * InfoDot stops listing them.
 *
 * Laravel finds this listener by itself (app/Listeners is discovered), so it is not registered anywhere else:
 * registering it by hand as well would apply every event twice.
 */
class ApplyConnectEvent
{
    public function __construct(private FollowInfoDotContext $follow) {}

    public function handle(ConnectEventReceived $event): void
    {
        if (str_starts_with($event->type, 'member.') && filled($event->personUuid)) {
            $user = User::where('infodot_user_uuid', $event->personUuid)->first();

            if ($user) {
                ($this->follow)($user);
            }

            return;
        }

        $name = $event->data['name'] ?? null;

        if ($event->type === ConnectEventReceived::COMPANY_UPDATED && filled($event->companyUuid) && is_string($name) && trim($name) !== '') {
            $team = Team::where('infodot_team_uuid', $event->companyUuid)->first();

            if ($team && $team->name !== $name) {
                $team->forceFill(['name' => mb_substr($name, 0, 255)])->save();
            }
        }
    }
}

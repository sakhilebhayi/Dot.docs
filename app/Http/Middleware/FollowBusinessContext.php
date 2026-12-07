<?php

namespace App\Http\Middleware;

use App\Actions\Ecosystem\FollowInfoDotContext;
use App\Models\User;
use Closure;
use Dot\Connect\Exceptions\ConnectUnavailable;
use Dot\Connect\Support\Connect;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;

/**
 * R-81: while a person works here, their companies and roles follow InfoDot within about a minute, instead of only
 * at sign-in.
 *
 * Does nothing unless DOTCONNECT_ENABLED is on, someone is signed in and their account is linked to InfoDot. It sits
 * at the end of the web group (bootstrap/app.php): after the session has started, and before every route's own
 * middleware and Livewire's persistent ones, so EnsureCompanyEntitled reads a workspace the person still has and
 * Livewire's update endpoint is covered too.
 *
 * The editor's machine paths (the sync poll, the last-chance autosave, the sync counters) are passed straight
 * through: the poll runs every second or two per open tab, and it must never wait on InfoDot or write anything for
 * this. Nothing is missed by that: a lost membership is applied by InfoDot's event and by the person's next ordinary
 * request (a Livewire save included), and DocumentPolicy answers the poll from the database every time, so an open
 * editor loses the document as soon as the membership row is gone.
 *
 * When InfoDot cannot be reached the request carries on with what is already known here: Dot.docs is not one of the
 * platforms that close when the answer is unknown (R-81 decision 4 names Finance, HR and Files). The failure is
 * logged once and InfoDot is not asked again for that person for a minute, so an outage costs one slow request a
 * minute and not every one. A person InfoDot has suspended is signed out.
 */
class FollowBusinessContext
{
    /** Routes that never follow: called constantly by an open editor, or by a page that is closing. */
    private const MACHINE_PATHS = ['documents.sync', 'documents.autosave', 'documents.sync-metrics'];

    /** How long InfoDot is left alone for a person after it could not be reached. */
    public const UNREACHABLE_SECONDS = 60;

    public function __construct(private FollowInfoDotContext $follow) {}

    public function handle(Request $request, Closure $next): Response
    {
        if (! Connect::enabled() || $request->routeIs(...self::MACHINE_PATHS)) {
            return $next($request);
        }

        $user = $request->user();

        if (! $user instanceof User || blank($user->infodot_user_uuid)) {
            return $next($request);
        }

        $unreachable = 'dotconnect:unreachable:'.$user->getKey();

        if (Cache::has($unreachable)) {
            return $next($request);
        }

        try {
            $outcome = ($this->follow)($user);
        } catch (ConnectUnavailable $e) {
            Cache::put($unreachable, true, self::UNREACHABLE_SECONDS);
            Log::warning('Dot Connect: the business context could not be read; carrying on with what is known here.', ['reason' => $e->reason]);

            return $next($request);
        }

        if ($outcome === FollowInfoDotContext::ENDED) {
            return $this->signOut($request);
        }

        if ($outcome !== FollowInfoDotContext::APPLIED) {
            return $next($request);
        }

        // The person may have just lost the company they were working in. The sync has cleared it as their current
        // team, and Jetstream opens their own workspace the next time the current team is read.
        $user->unsetRelation('currentTeam');

        return $next($request);
    }

    private function signOut(Request $request): Response
    {
        Auth::guard('web')->logout();

        if ($request->hasSession()) {
            $request->session()->invalidate();
            $request->session()->regenerateToken();
        }

        if ($request->expectsJson() || $request->headers->has('X-Livewire')) {
            return response()->json(['message' => 'Unauthenticated.'], 401);
        }

        return redirect()->route('login');
    }
}

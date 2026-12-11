<?php

namespace App\Console\Commands;

use App\Models\AccessRequest;
use App\Models\Comment;
use App\Models\Document;
use App\Models\Team;
use App\Models\User;
use Carbon\CarbonImmutable;
use Dot\Connect\Hub\Hub;
use Dot\Connect\Support\Connect;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Builder;

/**
 * Digital office, O5: tells InfoDot, for each company linked to it, what in its Dot.Docs documents waits for someone, and the figures
 * for its Dot.Docs card. A company's documents carry its team (deleted ones are left out by the model).
 *
 *   requests for access still pending (the owner decides on the Sharing page),
 *   open comment threads, one item per document with the count,
 *   public share links that end within a week, so they can be renewed or let go.
 *
 * Every item is the document owner's: it goes to them when they signed in through InfoDot, otherwise to the company's owners and admins.
 * The person asking for access may be outside the company, so neither their name nor their message is sent, and no comment text is.
 * Each report is the company's whole current set ("complete"). Nothing runs while Dot Connect is off.
 */
class ReportActivityToInfoDot extends Command
{
    protected $signature = 'docs:report-activity';

    protected $description = 'Send each linked company\'s access requests, open comments and ending share links to its InfoDot office.';

    /** InfoDot takes at most this many items in one report. */
    private const LIMIT = 100;

    /** A share link that ends within this many days is reported. */
    private const AHEAD_DAYS = 7;

    public function handle(Hub $hub): int
    {
        if (! Connect::enabled()) {
            $this->info('Dot Connect is off; nothing sent.');

            return self::SUCCESS;
        }

        $sent = 0;
        $failed = 0;

        Team::query()->whereNotNull('infodot_team_uuid')->where('personal_team', false)->orderBy('id')
            ->each(function (Team $team) use ($hub, &$sent, &$failed) {
                try {
                    $response = $hub->request()->post('/activity', [
                        'company' => $team->infodot_team_uuid,
                        'items' => $this->items($team),
                        'complete' => true,
                        'summary' => $this->summary($team),
                    ]);
                } catch (\Throwable $e) {
                    report($e);
                    $failed++;

                    return;
                }

                // 404: the company no longer holds Dot.Docs on InfoDot, or does not exist there. Nothing to tell it.
                $response->successful() || $response->status() === 404 ? $sent++ : $failed++;
            });

        $this->info("Reported for {$sent} companies, {$failed} not reached.");

        return self::SUCCESS;
    }

    /**
     * The company's figures for its Dot.Docs card. A figure with nothing in it is still sent, so the card can say none.
     *
     * @return list<array{label: string, count: int, tone: string, url: string}>
     */
    private function summary(Team $team): array
    {
        $requests = $this->accessRequests($team)->count();
        $comments = $this->openComments($team)->count();
        $ending = $this->endingLinks($team)->count();
        $documents = $this->documents($team)->count();
        $url = route('documents.index');

        return [
            ['label' => 'Access requests', 'count' => $requests, 'tone' => $requests > 0 ? 'attention' : 'normal', 'url' => $url],
            ['label' => 'Open comments', 'count' => $comments, 'tone' => $comments > 0 ? 'warning' : 'normal', 'url' => $url],
            ['label' => 'Share links ending this week', 'count' => $ending, 'tone' => $ending > 0 ? 'warning' : 'normal', 'url' => $url],
            ['label' => 'Documents', 'count' => $documents, 'tone' => 'normal', 'url' => $url],
        ];
    }

    /** @return list<array<string, string>> */
    private function items(Team $team): array
    {
        $today = CarbonImmutable::today();
        $requests = $this->accessRequests($team)->orderBy('created_at')->orderBy('id')->limit(self::LIMIT)->get();
        $threads = $this->openComments($team)->groupBy('document_id')->selectRaw('document_id, count(*) as open_count, min(created_at) as oldest')
            ->orderBy('document_id')->limit(self::LIMIT)->get();
        $ending = $this->endingLinks($team)->orderBy('share_expires_at')->orderBy('id')->limit(self::LIMIT)->get();

        $documents = Document::query()->whereIn('id', $requests->pluck('document_id')->merge($threads->pluck('document_id'))->unique())->get()->keyBy('id')
            ->union($ending->keyBy('id'));
        $people = User::query()->whereIn('id', $documents->pluck('owner_id')->filter()->unique())->whereNotNull('infodot_user_uuid')->pluck('infodot_user_uuid', 'id');
        $owner = fn (?Document $document) => $document !== null ? $people->get($document->owner_id) : null;

        $items = $requests->map(function (AccessRequest $request) use ($documents, $owner) {
            $document = $documents->get($request->document_id);
            $asked = CarbonImmutable::instance($request->created_at ?? now());

            return $this->item('access-'.$request->id, 'Access request: '.($document->title ?? 'a document'), 'Asked on '.$asked->format('j M'),
                'approval', 'high', $document !== null ? route('documents.share', $document->uuid) : route('documents.index'), $asked, $owner($document));
        });

        $items = $items->concat($threads->map(function (Comment $thread) use ($documents, $owner) {
            $document = $documents->get($thread->document_id);
            $count = (int) $thread->getAttribute('open_count');
            $oldest = CarbonImmutable::parse((string) $thread->getAttribute('oldest'));

            return $this->item('comments-'.$thread->document_id, $count.' open '.($count === 1 ? 'comment' : 'comments').': '.($document->title ?? 'a document'),
                'Oldest from '.$oldest->format('j M'), 'reply', 'normal', $document !== null ? route('documents.edit', $document->uuid) : route('documents.index'),
                $oldest, $owner($document));
        }));

        $items = $items->concat($ending->map(function (Document $document) use ($today, $owner) {
            $ends = CarbonImmutable::instance($document->share_expires_at ?? $today)->startOfDay();
            $item = $this->item('link-'.$document->id, 'Share link ends: '.$document->title, $ends->eq($today) ? 'Ends today' : 'Ends '.$ends->format('j M'),
                $ends->eq($today) ? 'due_today' : 'due_soon', 'normal', route('documents.share', $document->uuid), $ends->eq($today) ? $today : $ends->subDay(), $owner($document));

            return $item + ['due' => $ends->toDateString()];
        }));

        return array_values($items->sortBy([['priority', 'asc'], ['at', 'asc']])->take(self::LIMIT)->all());
    }

    /** @return Builder<Document> */
    private function documents(Team $team): Builder
    {
        return Document::query()->where('team_id', $team->id);
    }

    /** @return Builder<AccessRequest> */
    private function accessRequests(Team $team): Builder
    {
        return AccessRequest::query()->where('status', AccessRequest::PENDING)->whereIn('document_id', $this->documents($team)->select('id'));
    }

    /**
     * Unresolved comment threads (top-level comments).
     *
     * @return Builder<Comment>
     */
    private function openComments(Team $team): Builder
    {
        return Comment::query()->whereIn('document_id', $this->documents($team)->select('id'))->whereNull('parent_id')->whereNull('resolved_at');
    }

    /**
     * Public share links still open that end within the week.
     *
     * @return Builder<Document>
     */
    private function endingLinks(Team $team): Builder
    {
        return $this->documents($team)->where('is_public', true)->where('share_expires_at', '>', now())
            ->where('share_expires_at', '<=', CarbonImmutable::today()->addDays(self::AHEAD_DAYS)->endOfDay());
    }

    /** @return array<string, string> */
    private function item(string $id, string $title, string $what, string $kind, string $priority, string $url, CarbonImmutable $at, ?string $person): array
    {
        return array_filter([
            'id' => $id,
            'title' => mb_substr($title, 0, 160),
            'what' => $what,
            'kind' => $kind,
            'url' => $url,
            'at' => $at->toIso8601String(),
            'priority' => $priority,
            'audience' => $person !== null ? 'person' : 'approvers',
            'person' => $person,
        ], fn ($value) => $value !== null);
    }
}

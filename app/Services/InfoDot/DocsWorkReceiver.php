<?php

namespace App\Services\InfoDot;

use App\Actions\Ecosystem\FollowInfoDotContext;
use App\Actions\Ecosystem\ProvisionUserFromInfoDot;
use App\Documents\DocumentStore;
use App\Documents\Schema\BlockId;
use App\Exceptions\ClaimRequired;
use App\Files\FilesService;
use App\Models\DocsInfoDotWork;
use App\Models\DocumentTemplate;
use App\Models\Team;
use App\Models\User;
use Dot\Connect\Contracts\WorkReceiver;
use Dot\Connect\Exceptions\ConnectUnavailable;
use Dot\Connect\Hub\PersonContext;
use Dot\Connect\Jwt\Pass;
use Dot\Connect\Work\WorkOrder;
use Dot\Connect\Work\WorkReceipt;
use Dot\Connect\Work\WorkRefused;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Work contract 0.4.2 in Dot.docs (actionable workflows W2): a process step in InfoDot becomes a document here.
 *
 * The kind says what the document starts from: `document` (or none) is a blank document holding the step's
 * instructions and its checklist as tick boxes; any other kind is a built-in template named by its name as a slug
 * (`meeting-notes`), the same names the template links use. The document is made in the business the order names, filed
 * in that business's library, and belongs to the person the step is given to (or, with nobody named, the person who
 * started the run). Both must be allowed to write in that business here; InfoDot shows a refusal on the step.
 *
 * The step is finished when someone marks the document final here (review_state "final"), started once the document
 * has been saved after it was made, and cancelled when the document is binned. Opening it is never enough.
 *
 * The step's source is unique on docs_infodot_work, so the same step sent twice returns the document already made.
 */
class DocsWorkReceiver implements WorkReceiver
{
    /** The kind for a blank document. */
    public const BLANK = 'document';

    public function __construct(
        private PersonContext $context,
        private ProvisionUserFromInfoDot $provision,
        private FollowInfoDotContext $follow,
        private DocumentStore $documents,
        private FilesService $files,
        private CompanyVariables $companyVariables,
    ) {}

    public function create(WorkOrder $order, Pass $pass): WorkReceipt
    {
        $existing = DocsInfoDotWork::where('source', $order->source)->first();

        if ($existing !== null) {
            return self::receipt($existing);
        }

        $kind = $order->kind ?? self::BLANK;
        $template = $kind === self::BLANK ? null : self::builtIn($kind);

        if ($kind !== self::BLANK && $template === null) {
            throw new WorkRefused(WorkRefused::KIND_UNKNOWN);
        }

        $team = Team::where('infodot_team_uuid', $order->companyUuid)->first();

        if ($team === null) {
            throw new WorkRefused(WorkRefused::COMPANY_NOT_HERE);
        }

        $requester = $this->person($order->requestedBy);

        if ($requester === null || ! self::mayWrite($requester, $team)) {
            throw new WorkRefused(WorkRefused::NOT_ALLOWED);
        }

        $owner = $requester;

        if ($order->assigneeUuid !== null) {
            $owner = $this->person($order->assigneeUuid);

            if ($owner === null || ! $owner->belongsToTeam($team)) {
                throw new WorkRefused(WorkRefused::ASSIGNEE_NOT_IN_COMPANY);
            }

            if (! self::mayWrite($owner, $team)) {
                throw new WorkRefused(WorkRefused::ASSIGNEE_NOT_ALLOWED);
            }
        }

        $json = $template?->contentJson() ?? self::blank($order);

        // A template's company details (W3) are filled from the business's own profile, read before the transaction
        // so no InfoDot call holds it open. InfoDot unreachable: the details stay as visible placeholders.
        $variables = $template !== null
            ? CompanyVariables::fill(null, CompanyVariables::usedBy($this->companyVariables->for($owner, $team)['values'], $json))
            : [];

        try {
            $work = DB::transaction(function () use ($order, $team, $owner, $template, $json, $variables) {
                $attrs = ['team_id' => $team->id];
                if ($template !== null) {
                    $attrs['style_key'] = $template->style_key ?: 'report';
                    if (is_array($template->page_setup) && $template->page_setup !== []) {
                        $attrs['page_setup'] = $template->page_setup;
                    }
                }
                if ($variables !== []) {
                    $attrs['variables'] = $variables;
                }

                $document = $this->documents->create($owner, Str::limit($order->title, 255, ''), $json, $attrs, $this->files->root($team));

                return DocsInfoDotWork::create([
                    'team_id' => $team->id,
                    'source' => $order->source,
                    'document_id' => $document->id,
                    'link' => $order->link !== null ? Str::limit($order->link, 500, '') : null,
                    'context' => $order->context !== null ? Str::limit($order->context, 255, '') : null,
                ]);
            });
        } catch (UniqueConstraintViolationException) {
            // The same step arrived twice at once: the other request made the document. This one's is rolled back.
            $work = DocsInfoDotWork::where('source', $order->source)->firstOrFail();
        }

        return self::receipt($work);
    }

    public function status(string $companyUuid, array $sources): array
    {
        $team = Team::where('infodot_team_uuid', $companyUuid)->first();

        if ($team === null) {
            return [];
        }

        $found = [];

        DocsInfoDotWork::where('team_id', $team->id)->whereIn('source', $sources)->with('document')->get()
            ->each(function (DocsInfoDotWork $work) use (&$found) {
                $found[$work->source] = self::receipt($work);
            });

        return $found;
    }

    /** Where the document behind a step stands, in the contract's words. */
    public static function receipt(DocsInfoDotWork $work): WorkReceipt
    {
        $document = $work->document;

        if ($document === null || $document->trashed()) {
            return new WorkReceipt(ref: $document !== null ? (string) $document->uuid : 'gone-'.$work->id, status: WorkReceipt::CANCELLED);
        }

        $status = match (true) {
            $document->review_state === 'final' => WorkReceipt::DONE,
            (int) $document->version > 1 => WorkReceipt::STARTED,
            default => WorkReceipt::OPEN,
        };

        $doneBy = $status === WorkReceipt::DONE && $document->finalised_by !== null
            ? User::whereKey($document->finalised_by)->value('infodot_user_uuid')
            : null;

        return new WorkReceipt(
            ref: (string) $document->uuid,
            status: $status,
            url: route('documents.edit', $document->uuid),
            doneByUuid: is_string($doneBy) && $doneBy !== '' ? $doneBy : null,
            doneAt: $status === WorkReceipt::DONE ? $document->finalised_at?->toIso8601String() : null,
        );
    }

    /** The built-in template a kind names (its name as a slug), or null. */
    public static function builtIn(string $kind): ?DocumentTemplate
    {
        return DocumentTemplate::query()->where('is_global', true)->usable()->get()
            ->first(fn (DocumentTemplate $template) => Str::slug($template->name) === $kind);
    }

    /** Whether a person may add documents to this business: a member whose role here includes `create`. */
    private static function mayWrite(User $user, Team $team): bool
    {
        return $user->belongsToTeam($team) && $user->hasTeamPermission($team, 'create');
    }

    /**
     * A blank document for the step: its instructions as paragraphs and its checklist as tick boxes.
     *
     * @return array<string, mixed>
     */
    private static function blank(WorkOrder $order): array
    {
        $paragraph = fn (string $text) => ['type' => 'paragraph', 'attrs' => ['id' => BlockId::generate()], 'content' => [['type' => 'text', 'text' => $text]]];

        $content = [];
        foreach (preg_split('/\R+/', trim((string) $order->instructions)) ?: [] as $line) {
            if (trim($line) !== '') {
                $content[] = $paragraph(trim($line));
            }
        }

        if ($order->checklist !== []) {
            $content[] = ['type' => 'taskList', 'attrs' => ['id' => BlockId::generate()], 'content' => array_map(
                fn (string $item) => ['type' => 'taskItem', 'attrs' => ['checked' => false], 'content' => [$paragraph(Str::limit($item, 500, ''))]],
                array_values(array_filter($order->checklist, fn (string $item) => trim($item) !== '')),
            )];
        }

        return ['type' => 'doc', 'content' => $content !== [] ? $content : [['type' => 'paragraph', 'attrs' => ['id' => BlockId::generate()]]]];
    }

    /**
     * The local account for an InfoDot person, made from InfoDot's answer when this platform has not met them, and
     * joined to the businesses InfoDot lists for them.
     */
    private function person(string $uuid): ?User
    {
        $user = User::where('infodot_user_uuid', $uuid)->first();

        try {
            if ($user === null) {
                $person = $this->context->for($uuid)['person'] ?? null;

                if (! is_array($person) || ($person['status'] ?? null) !== 'active') {
                    return null;
                }

                $user = ($this->provision)(['user' => [
                    'uuid' => $uuid,
                    'email' => $person['email'] ?? null,
                    'email_verified' => ($person['email_verified'] ?? false) === true,
                    'name' => $person['name'] ?? null,
                ]]);
            }

            if ($user !== null && ($this->follow)($user) === FollowInfoDotContext::ENDED) {
                return null;
            }
        } catch (ClaimRequired) {
            // A local account with that address is waiting for its owner to prove it: nothing is linked on their behalf.
            return null;
        } catch (ConnectUnavailable) {
            // InfoDot could not be asked: go on with what is known here, and refuse if that is not enough.
        }

        return $user;
    }
}

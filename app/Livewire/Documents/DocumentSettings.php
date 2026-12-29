<?php

namespace App\Livewire\Documents;

use App\Audit\AuditLogger;
use App\Brand\Brand;
use App\Files\FilesService;
use App\Models\BrandKit;
use App\Models\DocsInfoDotWork;
use App\Models\Document;
use App\Models\Files\Obj;
use App\Models\Tag;
use App\Models\Team;
use App\Models\User;
use App\Print\PageSetup;
use App\Services\TagRepository;
use App\Styles\StyleEngine;
use App\Support\SignedIn;
use App\Support\TakeTurns;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Support\Facades\Cache;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Computed;
use Livewire\Component;

class DocumentSettings extends Component
{
    use AuthorizesRequests;
    use SignedIn;

    private const MARGIN_REGEX = '/^\d+(\.\d+)?(mm|cm|pt|in)$/';

    public Document $document;

    public string $title = '';

    public bool $showDeleteConfirm = false;

    public string $transferEmail = '';

    public ?int $folderId = null;

    public string $newTagName = '';

    public string $pageSize = 'A4';

    public string $orientation = 'portrait';

    public string $marginTop = '25mm';

    public string $marginRight = '20mm';

    public string $marginBottom = '25mm';

    public string $marginLeft = '20mm';

    public string $header = '';

    public string $footer = '';

    public string $headerAlign = PageSetup::DEFAULT_ALIGNMENT;

    public string $footerAlign = PageSetup::DEFAULT_ALIGNMENT;

    public function mount(string $uuid): void
    {
        $this->document = Document::where('uuid', $uuid)->firstOrFail();
        $this->authorize('update', $this->document);

        $this->title = $this->document->title;
        $this->folderId = $this->node()?->parent_id;

        $this->loadPageSetup();
    }

    /** The page setup form, from the document over its style (and its company brand, when it uses one). */
    private function loadPageSetup(): void
    {
        $setup = PageSetup::fromDocument($this->document, app(StyleEngine::class)->resolve($this->document));
        $this->pageSize = $setup->size;
        $this->orientation = $setup->orientation;
        $this->marginTop = $setup->margins['top'];
        $this->marginRight = $setup->margins['right'];
        $this->marginBottom = $setup->margins['bottom'];
        $this->marginLeft = $setup->margins['left'];
        $this->header = $setup->header;
        $this->footer = $setup->footer;
        $this->headerAlign = $setup->headerAlign;
        $this->footerAlign = $setup->footerAlign;
    }

    /**
     * page_setup is not document content (see .ai/rules/app.md's
     * DocumentStore-only-writer rule for content/content_json/etc.), so it
     * is written directly via ->update() and never goes through
     * DocumentStore::save(). Header/footer {{ variable }} templates are
     * substituted at print/PDF time (PrintRenderer::band()), not baked into
     * content/content_json, so a page-format-only change like this must
     * never re-save content, bump documents.version, or fire the on_save
     * webhook - see .ai/rules/print.md.
     */
    public function savePageSetup(): void
    {
        $this->authorize('update', $this->document);

        $this->validate([
            'pageSize' => 'required|in:A4,A3,Letter',
            'orientation' => 'required|in:portrait,landscape',
            'marginTop' => ['required', 'string', 'regex:'.self::MARGIN_REGEX],
            'marginRight' => ['required', 'string', 'regex:'.self::MARGIN_REGEX],
            'marginBottom' => ['required', 'string', 'regex:'.self::MARGIN_REGEX],
            'marginLeft' => ['required', 'string', 'regex:'.self::MARGIN_REGEX],
            'header' => 'nullable|string|max:200',
            'footer' => 'nullable|string|max:200',
            'headerAlign' => ['required', Rule::in(PageSetup::ALIGNMENTS)],
            'footerAlign' => ['required', Rule::in(PageSetup::ALIGNMENTS)],
        ]);

        $this->document->update([
            'page_setup' => [
                'size' => $this->pageSize,
                'orientation' => $this->orientation,
                'margins' => [
                    'top' => $this->marginTop,
                    'right' => $this->marginRight,
                    'bottom' => $this->marginBottom,
                    'left' => $this->marginLeft,
                ],
            ] + $this->bandOverrides(),
        ]);

        session()->flash('status', 'Page setup saved.');
    }

    /**
     * The header and footer, and where they stand, are stored only when they differ from what the style (and the company brand) gives:
     * saving the margins must not freeze the brand's footer into this document, or a later change to the brand
     * would never reach it (R2-3c).
     *
     * @return array<string, string>
     */
    private function bandOverrides(): array
    {
        $style = app(StyleEngine::class)->resolve($this->document);
        $page = is_array($style->tokens['page'] ?? null) ? $style->tokens['page'] : [];
        $overrides = [];

        foreach (['header' => $this->header, 'footer' => $this->footer] as $band => $value) {
            if ($value !== (string) ($page[$band] ?? '')) {
                $overrides[$band] = $value;
            }
        }

        foreach (['headerAlign' => $this->headerAlign, 'footerAlign' => $this->footerAlign] as $band => $value) {
            if ($value !== ($page[$band] ?? PageSetup::DEFAULT_ALIGNMENT)) {
                $overrides[$band] = $value;
            }
        }

        return $overrides;
    }

    /** Whether this document uses its company's brand kit (R2-3c). Not an action: protected. */
    protected function usesBrand(): bool
    {
        return Brand::forDocument($this->document) !== null;
    }

    protected function companyKit(): ?BrandKit
    {
        return $this->document->team_id === null ? null : BrandKit::where('team_id', $this->document->team_id)->first();
    }

    public function setBrand(bool $on): void
    {
        $this->authorize('update', $this->document);

        $kit = $this->companyKit();
        $this->document->forceFill(['brand_kit_id' => $on && $kit !== null ? $kit->id : null])->save();
        app(AuditLogger::class)->record('document.brand_'.($on && $kit !== null ? 'on' : 'off'), $this->document);
        // The footer the form shows comes from the brand: show the one that now applies.
        $this->loadPageSetup();

        session()->flash('status', $on && $kit !== null ? 'This document now uses the company brand.' : 'This document no longer uses the company brand.');
    }

    public function save(): void
    {
        $this->authorize('update', $this->document);
        $this->validate(['title' => 'required|string|max:255']);

        // Title only. Publishing lives on the Share page, which requires the
        // `manage` right and writes a share.updated audit row; this form
        // needs only `update`, so it must never touch `is_public`.
        $this->document->update([
            'title' => $this->title,
        ]);

        $this->dispatch('settings-saved');
        session()->flash('status', 'Settings saved.');
    }

    /**
     * Every folder offered here belongs to the document's OWN workspace -
     * the team its tree node sits in, never the session's current team - so
     * a document can never be filed under another team's folder. The tree
     * root is offered as "the root" rather than left out: in the shared
     * Dot.Files tree everything is inside a folder, and the root is the one
     * that always exists.
     *
     * @return list<array{id:int,uuid:string,label:string,depth:int}>
     */
    #[Computed]
    public function availableFolders(): array
    {
        $node = $this->node();

        return $node === null ? [] : app(FilesService::class)->folderChoices($node->team_id);
    }

    /**
     * The document's node in the shared tree, filed at its workspace root if
     * it has none yet.
     *
     * Null only for a document whose owner has no team at all - impossible
     * through Jetstream's CreateNewUser, reachable from a factory, and a
     * 500 rather than an empty picker if this pretended otherwise.
     */
    public function node(): ?Obj
    {
        $node = $this->document->node()->first();

        if ($node !== null) {
            return $node;
        }

        $team = $this->document->team ?? $this->document->owner?->personalTeam();

        if ($team === null) {
            return null;
        }

        $files = app(FilesService::class);

        return $files->registerDocument($this->document, $files->root($team));
    }

    public function moveToFolder(): void
    {
        $this->authorize('update', $this->document);

        $node = $this->node();

        if ($node === null) {
            $this->addError('folderId', 'This document has no workspace to file it in.');

            return;
        }

        // The "the root" <option> submits an empty string, which Livewire
        // casts to 0 for a ?int property, not null -- normalize it here so
        // an empty pick means the workspace root rather than object id 0.
        $destination = $this->folderId
            ? Obj::query()->whereKey($this->folderId)->first()
            : ($node->team !== null ? app(FilesService::class)->root($node->team) : null);

        if ($destination === null || ! $destination->isFolder() || $destination->team_id !== $node->team_id) {
            $this->addError('folderId', 'That folder is not available for this document.');

            return;
        }

        try {
            app(FilesService::class)->moveObject($node, $destination, $this->actor());
        } catch (ValidationException $e) {
            $this->addError('folderId', collect($e->errors())->flatten()->first() ?? 'That move is not allowed.');

            return;
        }

        $this->folderId = $destination->id;
        unset($this->availableFolders);
        session()->flash('status', 'Document moved.');
    }

    /** @return Collection<int, Tag> */
    #[Computed]
    public function tags(): Collection
    {
        return $this->document->tags()->orderBy('name')->get();
    }

    public function addTag(): void
    {
        $this->authorize('update', $this->document);

        $name = trim($this->newTagName);
        if ($name === '') {
            return;
        }

        $tag = app(TagRepository::class)->findOrCreate($this->actor(), $this->document->team_id, $name);
        $this->document->tags()->syncWithoutDetaching([$tag->id]);

        $this->newTagName = '';
    }

    public function removeTag(int $tagId): void
    {
        $this->authorize('update', $this->document);
        $this->document->tags()->detach($tagId);
    }

    /**
     * Hand the document to someone else in its company (R2-1 / S-12).
     *
     * Only a member of the document's own team can receive it: before this, any account on the platform could, which
     * moved a company's document out of the company with no record. One message covers "no such account" and "not in
     * this company", so the form cannot be used to test which addresses have accounts. The handover is audited, and
     * the previous owner keeps editing (as a collaborator when their team role alone would not let them), as the form
     * says.
     */
    public function transferOwnership(): void
    {
        $this->authorize('delete', $this->document);
        $this->validate(['transferEmail' => 'required|email|max:255']);

        $document = $this->document;
        $team = $document->team instanceof Team ? $document->team : null;
        $newOwner = User::whoHasTheAddress($this->transferEmail);

        if (! $team || ! $newOwner || ! $newOwner->belongsToTeam($team)) {
            throw ValidationException::withMessages([
                'transferEmail' => $team
                    ? 'You can only hand this document to someone in '.$team->name.'. Invite them to the company first.'
                    : 'This document is not filed in a company, so it cannot be handed over.',
            ]);
        }

        if ($newOwner->id === $document->owner_id) {
            throw ValidationException::withMessages(['transferEmail' => 'They already own this document.']);
        }

        $from = $document->owner_id;
        $previousOwner = User::find($from);

        TakeTurns::fresh($document, function () use ($document, $newOwner, $previousOwner, $from) {
            // Handed over on another screen since this page was opened: that decision stands.
            if ($document->owner_id !== $from) {
                throw ValidationException::withMessages(['transferEmail' => 'Somebody else handed this document over a moment ago.']);
            }

            $document->forceFill(['owner_id' => $newOwner->id])->save();

            // Whoever owned it keeps editing it - also when an admin made the handover for them.
            if ($previousOwner instanceof User && ! $previousOwner->can('update', $document->fresh())) {
                $document->collaborators()->updateOrCreate(['user_id' => $previousOwner->id], ['role' => 'editor']);
            }

            app(AuditLogger::class)->record('document.owner_transferred', $document, [
                'reason' => 'handed_over',
                'from_user_id' => $from,
                'to_user_id' => $newOwner->id,
            ]);
        });

        Cache::forget("doc.content.{$document->uuid}");
        Cache::forget("doc.record.{$document->uuid}");

        $this->transferEmail = '';
        session()->flash('status', 'Ownership transferred to '.$newOwner->name.'.');
    }

    /**
     * Deleting goes through FilesService, never straight to
     * $document->delete(). The service soft-deletes the document (it keeps
     * its own trash/restore lifecycle) AND drops its `objects` row in the
     * same transaction; a raw delete leaves that row behind, where it is
     * invisible in every listing but still counts as "something is filed in
     * here" the next time somebody tries to delete the folder that held it.
     * See App\Files\FilesService::deleteObject and .ai/rules/files.md.
     */
    public function delete(): void
    {
        $this->authorize('delete', $this->document);

        $node = $this->node();

        if ($node === null) {
            // No workspace to file it in, so there is no tree row either -
            // only reachable for a team-less factory account.
            $this->document->delete();
            app(AuditLogger::class)->record('document.deleted', $this->document);
        } else {
            app(FilesService::class)->deleteObject($node, $this->actor());
        }

        $this->redirect(route('documents.index'));
    }

    /**
     * Mark the document final (actionable workflows W2): its content is agreed. A document made for an InfoDot process
     * step ticks that step; any document can be marked. It stays editable.
     */
    public function markFinal(): void
    {
        $this->authorize('update', $this->document);

        if ($this->document->review_state !== 'final') {
            $this->document->forceFill(['review_state' => 'final', 'finalised_by' => $this->actor()->id, 'finalised_at' => now()])->save();
            app(AuditLogger::class)->record('document.finalised', $this->document);
        }

        session()->flash('status', 'Marked final.');
        $this->redirect(route('documents.settings', $this->document->uuid), navigate: true);
    }

    /** Put a final document back to draft: a step it ticked in InfoDot is opened again. */
    public function markDraft(): void
    {
        $this->authorize('update', $this->document);

        if ($this->document->review_state === 'final') {
            $this->document->forceFill(['review_state' => 'draft', 'finalised_by' => null, 'finalised_at' => null])->save();
            app(AuditLogger::class)->record('document.reopened', $this->document);
        }

        session()->flash('status', 'Back to draft.');
        $this->redirect(route('documents.settings', $this->document->uuid), navigate: true);
    }

    public function render(): View
    {
        $kit = $this->companyKit();
        $finalisedBy = $this->document->review_state === 'final' && $this->document->finalised_by !== null
            ? User::whereKey($this->document->finalised_by)->value('name')
            : null;

        return view('livewire.documents.document-settings', [
            // Only what the page shows: the kit's name, never the whole record.
            'brandName' => $kit?->name,
            'usesBrand' => $kit !== null && $this->usesBrand(),
            'finalisedBy' => is_string($finalisedBy) ? $finalisedBy : null,
            'processStep' => DocsInfoDotWork::where('document_id', $this->document->id)->first(['source', 'context', 'link']),
        ])
            ->layout('layouts.app')
            ->title('Settings for '.$this->document->title);
    }
}

<?php

namespace App\Observers;

use App\Files\FilesService;
use App\Models\DocsInfoDotWork;
use App\Models\Document;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

class DocumentObserver
{
    /**
     * Assign a UUID before the document is first saved.
     */
    public function creating(Document $document): void
    {
        $document->uuid = (string) Str::uuid();
    }

    /**
     * Bust caches whenever the document changes. Version snapshotting and
     * webhook firing now live in App\Documents\DocumentStore, the single
     * write path for document content.
     */
    public function updated(Document $document): void
    {
        $this->bustDocumentCache($document);

        // A document made for an InfoDot process step tells InfoDot when it is marked final or back to draft, and the
        // first time it is saved after being made (started). Other saves change nothing there, so they say nothing.
        if ($document->wasChanged('review_state') || ($document->wasChanged('version') && (int) $document->getOriginal('version') === 1)) {
            DocsInfoDotWork::reportFor($document->id);
        }
    }

    public function deleted(Document $document): void
    {
        $this->bustDocumentCache($document);
        $this->freeSlug($document);
        DocsInfoDotWork::reportFor($document->id);
    }

    /**
     * A document taken out of the trash needs somewhere to BE.
     *
     * FilesService::deleteObject() drops the tree row when it soft-deletes a
     * document (that is what makes it leave the browser at once), so a
     * restore has to file it again or the document would come back invisible
     * - present in the database, listed by nothing. It lands at the team
     * root rather than its old folder: the folder may not exist any more,
     * and the root is the one place that always does.
     */
    public function restored(Document $document): void
    {
        $this->bustDocumentCache($document);
        DocsInfoDotWork::reportFor($document->id);

        if ($document->node()->exists()) {
            return;
        }

        $team = $document->team ?? $document->owner?->personalTeam();

        if ($team !== null) {
            $files = app(FilesService::class);
            $files->registerDocument($document, $files->root($team));
        }
    }

    /**
     * A soft-deleted document must not permanently reserve its published
     * address: `documents.slug` has a plain unique index, not one scoped to
     * exclude `deleted_at`, so leaving the slug in place means a trashed
     * document blocks every future document from ever claiming that name
     * (and the ShareManager::saveSlug() "somebody has already taken that
     * address" message would be actively misleading about who).
     *
     * Runs through the query builder rather than $document->update(): a
     * mass-update Eloquent query does not fire model events, so this cannot
     * recurse into `updated`/`deleted` again, and it works via
     * `withTrashed()` because the row already carries `deleted_at` by the
     * time this observer method runs. Restore does not bring the slug back
     * - keeping that semantics simple is a deliberate choice, not an
     * oversight.
     */
    private function freeSlug(Document $document): void
    {
        if ($document->slug === null) {
            return;
        }

        Document::withTrashed()->whereKey($document->getKey())->update(['slug' => null]);
        $document->slug = null;
    }

    private function bustDocumentCache(Document $document): void
    {
        Cache::forget("doc.content.{$document->uuid}");
    }
}

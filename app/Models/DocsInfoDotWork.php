<?php

namespace App\Models;

use App\Services\InfoDot\DocsWorkReceiver;
use Dot\Connect\Work\WorkUpdates;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A step of a business process in InfoDot that is done here as a document (work contract 0.4.2): the source names the
 * step, the document is the one made for it. Read only by the work receiver and the editor's notice, both of which
 * filter by team or document themselves.
 *
 * @property int $id
 * @property int $team_id
 * @property string $source
 * @property int|null $document_id
 * @property string|null $link
 * @property string|null $context
 * @property-read Document|null $document
 */
class DocsInfoDotWork extends Model
{
    protected $table = 'docs_infodot_work';

    protected $guarded = ['id'];

    /**
     * Where InfoDot explains this step: only a step InfoDot sent, on the site its own link leads to. InfoDot decides there who
     * may read it; nothing about the work goes along.
     */
    public function stepHelpUrl(): ?string
    {
        if (preg_match('/^infodot:process-step:([0-9a-f-]{36})$/', (string) $this->source, $step) !== 1) {
            return null;
        }

        $site = parse_url((string) $this->link);

        return is_array($site) && ($site['scheme'] ?? null) === 'https' && isset($site['host']) ? 'https://'.$site['host'].'/steps/'.$step[1].'/help' : null;
    }

    /**
     * Tell InfoDot where the step behind this document stands, straight after the response. A failure is left for
     * InfoDot's own check, which asks again within a minute.
     */
    public static function reportFor(int $documentId): void
    {
        if (! self::where('document_id', $documentId)->exists()) {
            return;
        }

        dispatch(function () use ($documentId) {
            self::where('document_id', $documentId)->get()
                ->each(fn (self $work) => app(WorkUpdates::class)->tryReport($work->source, DocsWorkReceiver::receipt($work)));
        })->afterResponse();
    }

    /** @return BelongsTo<Document, $this> */
    public function document(): BelongsTo
    {
        return $this->belongsTo(Document::class)->withTrashed();
    }
}

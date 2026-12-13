<?php

namespace App\Models;

use App\Documents\Import\HtmlToJson;
use App\Documents\Schema\DocumentSchema;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class DocumentTemplate extends Model
{
    protected $fillable = [
        'name',
        'category',
        'description',
        'content',
        'is_global',
        'team_id',
        'created_by',
        'content_json',
        'style_key',
        'page_setup',
        'template_key',
        'version',
        'status',
        'owner',
        'reviewed_on',
        'review_due_on',
        'jurisdiction',
        'qa_status',
        'processes',
        'stages',
        'notice',
        'sample_data',
    ];

    protected $casts = [
        'is_global' => 'boolean',
        'content_json' => 'array',
        'page_setup' => 'array',
        'reviewed_on' => 'date',
        'review_due_on' => 'date',
        'processes' => 'array',
        'stages' => 'array',
        'sample_data' => 'boolean',
    ];

    /**
     * The template standard's statuses (T1). Built-ins are published; a retired one stays in the table, so documents
     * made from it are unaffected, but nobody can start a new document from it.
     *
     * @var list<string>
     */
    public const STATUSES = ['draft', 'in_review', 'published', 'retired'];

    public const RETIRED = 'retired';

    /**
     * The categories a template may be filed under: the gallery's tabs, "Save as a template" and a company's own edits
     * all use this one list (T5; the save sheet used to accept only six of them).
     *
     * @var list<string>
     */
    public const CATEGORIES = ['report', 'proposal', 'plan', 'procedure', 'policy', 'people', 'letter', 'notes', 'resume', 'blog', 'general'];

    /** The places a template is written for, and how the gallery names them. */
    public const JURISDICTIONS = ['ZA' => 'South Africa', 'any' => 'Any country'];

    /**
     * The templates a person may use: the global set, their team's, and the
     * ones they wrote themselves.
     *
     * It is a scope rather than three copies of the same `where` closure
     * because it is a VISIBILITY rule - the gallery, the gallery's
     * useTemplate() and the smart-save sheet's picker all ask the same
     * question, and a rule that decides who can read another team's template
     * is exactly the kind that must not drift between call sites.
     *
     * @param  Builder<DocumentTemplate>  $query
     * @return Builder<DocumentTemplate>
     */
    public function scopeVisibleTo(Builder $query, User $user): Builder
    {
        return $query->where(function (Builder $q) use ($user) {
            $q->where('is_global', true)->orWhere('created_by', $user->id);

            if ($user->currentTeam) {
                $q->orWhere('team_id', $user->currentTeam->id);
            }
        })->usable();
    }

    /**
     * Templates a new document may start from: anything not retired. A company's own templates have no status at all,
     * and a plain `status != 'retired'` would drop them too (NULL compares as unknown), so NULL is let through by name.
     *
     * @param  Builder<DocumentTemplate>  $query
     * @return Builder<DocumentTemplate>
     */
    public function scopeUsable(Builder $query): Builder
    {
        return $query->where(fn (Builder $q) => $q->whereNull('status')->orWhere('status', '!=', self::RETIRED));
    }

    /** "South Africa" for a template written for South Africa; null when it applies anywhere or does not say. */
    public function jurisdictionLabel(): ?string
    {
        return $this->jurisdiction === 'ZA' ? self::JURISDICTIONS['ZA'] : null;
    }

    /**
     * The template's content as Dot.Doc JSON.
     *
     * Same fallback DocumentStore::json() applies to a document, shared via
     * HtmlToJson::fromStored(): a template stored before Task 11 has only
     * the `content` HTML column, so it converts on read rather than blocking
     * the gallery.
     *
     * @return array<string,mixed>
     */
    public function contentJson(): array
    {
        return app(HtmlToJson::class)->fromStored($this->content_json, $this->content, app(DocumentSchema::class));
    }

    /** @return BelongsTo<User, $this> */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /** @return BelongsTo<Team, $this> */
    public function team(): BelongsTo
    {
        return $this->belongsTo(Team::class);
    }
}

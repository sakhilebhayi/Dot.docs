<?php

namespace App\Livewire\Documents;

use App\Documents\DocumentStore;
use App\Models\DocumentTemplate;
use App\Models\Team;
use App\Services\InfoDot\CompanyVariables;
use App\Support\SignedIn;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Attributes\On;
use Livewire\Component;

class TemplateGallery extends Component
{
    use SignedIn;

    public bool $show = false;

    public string $activeCategory = 'all';

    /** T5: words to find a template by (its name, description or category), with the category tabs. */
    public string $search = '';

    /** T5: the template shown in the preview pane, if any. Re-read through visibleTo() on every render, so a guessed id shows nothing. */
    public ?int $previewId = null;

    /** How many templates the "Recently used" row shows. */
    public const RECENT = 4;

    /** "Fill in my business details": the company details go into the new document's variables (W3). On by default. */
    public bool $fillCompanyDetails = true;

    /** The built-in template a link asked for (?template=meeting-notes), shown first. */
    #[Locked]
    public ?int $suggestedId = null;

    /**
     * The navigator rail links to /documents?gallery=1, so the gallery has to
     * be open on arrival - server-side, not after a JavaScript round trip.
     *
     * An InfoDot process step links to /documents?gallery=1&template=<name>,
     * the built-in template's name as a slug (built-in names are what the
     * seeders key on, so they are the same in every copy of the database,
     * where ids are not). Only a built-in template can be named this way; an
     * unknown name opens the gallery as usual. Nothing is created until the
     * person presses Use it.
     */
    public function mount(): void
    {
        $this->show = request()->boolean('gallery');

        $name = request()->query('template');
        if (is_string($name) && $name !== '') {
            $this->suggestedId = DocumentTemplate::query()->where('is_global', true)->usable()->get(['id', 'name'])
                ->first(fn (DocumentTemplate $template) => Str::slug($template->name) === $name)?->id;
            $this->show = $this->show || $this->suggestedId !== null;
        }
    }

    #[Computed]
    public function suggested(): ?DocumentTemplate
    {
        return $this->suggestedId === null ? null
            : DocumentTemplate::query()->where('is_global', true)->usable()->whereKey($this->suggestedId)->first();
    }

    #[On('open')]
    public function open(): void
    {
        $this->show = true;
    }

    public function close(): void
    {
        $this->show = false;
        $this->previewId = null;
    }

    public function preview(int $templateId): void
    {
        $this->previewId = $templateId;
    }

    public function closePreview(): void
    {
        $this->previewId = null;
    }

    public function clearFilters(): void
    {
        $this->search = '';
        $this->activeCategory = 'all';
    }

    /** The template in the preview pane: visible to this person and not retired, otherwise none. */
    #[Computed]
    public function previewed(): ?DocumentTemplate
    {
        return $this->previewId === null ? null
            : DocumentTemplate::query()->visibleTo($this->actor())->whereKey($this->previewId)->first();
    }

    /**
     * The templates this person last started a document from, newest first, still visible to them now (a template
     * since retired, deleted or no longer shared with their company drops out). Shown only while nothing is filtered.
     *
     * @return Collection<int, DocumentTemplate>
     */
    #[Computed]
    public function recent(): Collection
    {
        $user = $this->actor();

        $ids = DB::table('document_template_uses')->where('user_id', $user->id)
            ->orderByDesc('used_at')->orderByDesc('id')->limit(self::RECENT * 3)->pluck('document_template_id')->all();

        if ($ids === []) {
            return new Collection;
        }

        $order = array_flip($ids);

        return DocumentTemplate::query()->visibleTo($user)->whereIn('id', $ids)->get()
            ->sortBy(fn (DocumentTemplate $template) => $order[$template->id])->take(self::RECENT)->values();
    }

    /** @return array<mixed> */
    #[Computed]
    public function categories(): array
    {
        return ['all', 'report', 'proposal', 'plan', 'procedure', 'policy', 'people', 'letter', 'notes', 'resume', 'blog', 'general'];
    }

    /** @return Collection<int, DocumentTemplate> */
    #[Computed]
    public function templates(): Collection
    {
        $user = $this->actor();

        $words = trim($this->search);

        return DocumentTemplate::query()
            ->visibleTo($user)
            ->when($this->activeCategory !== 'all', fn ($q) => $q->where('category', $this->activeCategory))
            ->when($words !== '', function (Builder $q) use ($words) {
                foreach (preg_split('/\s+/', mb_substr($words, 0, 80)) ?: [] as $word) {
                    $like = '%'.addcslashes(mb_strtolower($word), '%_\\').'%';
                    $q->where(fn (Builder $w) => $w->whereRaw("LOWER(name) LIKE ? ESCAPE '\\'", [$like])
                        ->orWhereRaw("LOWER(COALESCE(description, '')) LIKE ? ESCAPE '\\'", [$like])
                        ->orWhereRaw("LOWER(category) LIKE ? ESCAPE '\\'", [$like]));
                }
            })
            ->orderBy('is_global', 'desc')
            ->orderBy('name')
            ->get();
    }

    /**
     * The business details a new document here would be filled with: the company the person stands in, which is where
     * useTemplate() files the document.
     *
     * @return array{values: array<string, string>, from_infodot: bool, unreachable: bool}
     */
    #[Computed]
    public function companyDetails(): array
    {
        $team = $this->actor()->currentTeam;

        return $team instanceof Team
            ? app(CompanyVariables::class)->for($this->actor(), $team)
            : ['values' => [], 'from_infodot' => false, 'unreachable' => false];
    }

    public function useTemplate(int $templateId): void
    {
        $user = $this->actor();

        // Scope to the same visibility rule as the templates() list: global,
        // the user's own team, or authored by the user. Prevents an
        // authenticated user from pulling another team's private template
        // content by guessing/incrementing the templateId argument.
        $template = DocumentTemplate::query()->visibleTo($user)->whereKey($templateId)->firstOrFail();

        // Content goes in as JSON through DocumentStore, which renders the
        // HTML, numbers the outline against the template's own style and
        // fills search_text/word_count - see .ai/rules/app.md. The style and
        // page setup travel with the content: a mining production report on
        // the default portrait `report` style is not the template.
        $attrs = ['style_key' => $template->style_key ?: 'report'];
        if (is_array($template->page_setup) && $template->page_setup !== []) {
            $attrs['page_setup'] = $template->page_setup;
        }

        $json = $template->contentJson();
        if ($this->fillCompanyDetails) {
            $variables = CompanyVariables::fill(null, CompanyVariables::usedBy($this->companyDetails()['values'], $json));
            if ($variables !== []) {
                $attrs['variables'] = $variables;
            }
        }

        $document = app(DocumentStore::class)->create($user, $template->name, $json, $attrs);

        // T5: remembered for this person's "Recently used" row. One row per person and template, moved forward.
        DB::table('document_template_uses')->upsert(
            [['user_id' => $user->id, 'document_template_id' => $template->id, 'used_at' => now()]],
            ['user_id', 'document_template_id'],
            ['used_at'],
        );

        $this->redirect(route('documents.edit', $document->uuid), navigate: true);
    }

    public function render(): View
    {
        return view('livewire.documents.template-gallery');
    }
}

<?php

namespace App\Livewire\Documents;

use App\Documents\DocumentStore;
use App\Models\DocumentTemplate;
use App\Models\Team;
use App\Services\InfoDot\CompanyJourney;
use App\Services\InfoDot\CompanyVariables;
use App\Support\SignedIn;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Attributes\On;
use Livewire\Component;

class TemplateGallery extends Component
{
    use AuthorizesRequests;
    use SignedIn;

    public bool $show = false;

    public string $activeCategory = 'all';

    /** T5: words to find a template by (its name, description or category), with the category tabs. */
    public string $search = '';

    /** T5: the template shown in the preview pane, if any. Re-read through visibleTo() on every render, so a guessed id shows nothing. */
    public ?int $previewId = null;

    /** T5: the company template whose details are open for editing in the preview pane. */
    public ?int $editingId = null;

    public string $editName = '';

    public string $editCategory = 'general';

    public string $editDescription = '';

    /** T5: the company template waiting for its delete to be confirmed. */
    public ?int $confirmingDeleteId = null;

    /** What the last copy, edit or delete did, said once in the preview pane or above the list. */
    public ?string $notice = null;

    /** How many templates the "Recently used" row shows. */
    public const RECENT = 4;

    /** How many templates the "For your business" row shows. */
    public const FOR_YOUR_BUSINESS = 3;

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
        $this->editingId = null;
        $this->confirmingDeleteId = null;
        $this->notice = null;
    }

    public function closePreview(): void
    {
        $this->previewId = null;
        $this->editingId = null;
        $this->confirmingDeleteId = null;
    }

    /** May this person rename, describe, recategorise or delete the template (DocumentTemplatePolicy)? */
    public function canManage(DocumentTemplate $template): bool
    {
        return $this->actor()->can('manage', $template);
    }

    /** The company a copy would go into, when this person may make one there: the company they stand in. */
    public function copyTarget(DocumentTemplate $template): ?Team
    {
        $team = $this->actor()->currentTeam;

        return $team instanceof Team && $this->actor()->can('copyInto', [$template, $team]) ? $team : null;
    }

    /**
     * T5, the business level: a built-in template copied into the company the person stands in, as the company's own.
     * The built-in is not changed. The copy keeps the content, style, page setup and the standard's place, notice and
     * processes, but no template key (the seeders only ever find built-ins by it) and no review status (a company's
     * template is the company's to keep current).
     */
    public function copyToCompany(int $templateId): void
    {
        $user = $this->actor();
        $template = DocumentTemplate::query()->visibleTo($user)->where('is_global', true)->whereKey($templateId)->firstOrFail();
        $team = $user->currentTeam;
        abort_unless($team instanceof Team, 403);
        $this->authorize('copyInto', [$template, $team]);

        $copy = DocumentTemplate::create([
            'name' => $template->name,
            'category' => $template->category,
            'description' => $template->description,
            'content' => $template->content,
            'content_json' => $template->contentJson(),
            'style_key' => $template->style_key,
            'page_setup' => $template->page_setup,
            'jurisdiction' => $template->jurisdiction,
            'notice' => $template->notice,
            'processes' => $template->processes,
            'stages' => $template->stages,
            'sample_data' => $template->sample_data,
            'is_global' => false,
            'team_id' => $team->id,
            'created_by' => $user->id,
        ]);

        $this->previewId = $copy->id;
        $this->startEditing($copy->id);
        $this->notice = 'Copied for '.$team->name.'. Give it a name your team will recognise; the built-in stays as it was.';
    }

    public function startEditing(int $templateId): void
    {
        $template = $this->manageable($templateId);

        $this->editingId = $template->id;
        $this->editName = $template->name;
        $this->editCategory = in_array($template->category, DocumentTemplate::CATEGORIES, true) ? $template->category : 'general';
        $this->editDescription = (string) $template->description;
        $this->confirmingDeleteId = null;
        $this->notice = null;
    }

    public function cancelEditing(): void
    {
        $this->editingId = null;
        $this->resetValidation();
    }

    public function saveDetails(): void
    {
        if ($this->editingId === null) {
            return;
        }

        $template = $this->manageable($this->editingId);

        $this->validate([
            'editName' => ['required', 'string', 'max:255'],
            'editCategory' => ['required', Rule::in(DocumentTemplate::CATEGORIES)],
            'editDescription' => ['nullable', 'string', 'max:500'],
        ], [], ['editName' => 'name', 'editCategory' => 'category', 'editDescription' => 'description']);

        $template->update([
            'name' => trim($this->editName),
            'category' => $this->editCategory,
            'description' => trim($this->editDescription) === '' ? null : trim($this->editDescription),
        ]);

        $this->editingId = null;
        $this->notice = 'Saved. Documents already made from it are not changed.';
    }

    public function askToDelete(int $templateId): void
    {
        $this->confirmingDeleteId = $this->manageable($templateId)->id;
        $this->editingId = null;
        $this->notice = null;
    }

    public function cancelDelete(): void
    {
        $this->confirmingDeleteId = null;
    }

    /** Deletes a company's or a person's own template. Documents made from it are separate copies and stay. */
    public function deleteTemplate(): void
    {
        if ($this->confirmingDeleteId === null) {
            return;
        }

        $template = $this->manageable($this->confirmingDeleteId);
        $name = $template->name;
        $template->delete();

        $this->confirmingDeleteId = null;
        $this->previewId = null;
        $this->notice = '“'.$name.'” was deleted. Documents made from it stay as they are.';
    }

    /** A template this person may see AND manage; another company's id is not found, a built-in is refused. */
    private function manageable(int $templateId): DocumentTemplate
    {
        $template = DocumentTemplate::query()->visibleTo($this->actor())->whereKey($templateId)->firstOrFail();
        $this->authorize('manage', $template);

        return $template;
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

    /**
     * Where the company the person stands in is on its InfoDot journey, or null (no company, not linked, InfoDot out of
     * reach). Read from the cached person context, so the gallery never waits on InfoDot for it.
     *
     * @return array{stage: string, stage_name: string, level: int|null, level_name: string|null}|null
     */
    #[Computed]
    public function journey(): ?array
    {
        $team = $this->actor()->currentTeam;

        return $team instanceof Team ? app(CompanyJourney::class)->for($this->actor(), $team) : null;
    }

    /**
     * "For your business": a few built-in templates for the company's journey stage, those made for that stage alone
     * first, then by name. Empty when the stage is unknown. Shown only while nothing is filtered.
     *
     * @return Collection<int, DocumentTemplate>
     */
    #[Computed]
    public function forYourBusiness(): Collection
    {
        $stage = $this->journey['stage'] ?? null;

        if ($stage === null) {
            return new Collection;
        }

        return DocumentTemplate::query()->visibleTo($this->actor())->where('is_global', true)->get()
            ->filter(fn (DocumentTemplate $template) => in_array($stage, (array) $template->stages, true))
            ->sortBy([
                fn (DocumentTemplate $a, DocumentTemplate $b) => count((array) $a->stages) <=> count((array) $b->stages),
                fn (DocumentTemplate $a, DocumentTemplate $b) => strcmp($a->name, $b->name),
            ])
            ->take(self::FOR_YOUR_BUSINESS)->values();
    }

    /** @return array<mixed> */
    #[Computed]
    public function categories(): array
    {
        return ['all', ...DocumentTemplate::CATEGORIES];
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
                    $like = '%'.str_replace(['!', '%', '_'], ['!!', '!%', '!_'], mb_strtolower($word)).'%';
                    $q->where(fn (Builder $w) => $w->whereRaw("LOWER(name) LIKE ? ESCAPE '!'", [$like])
                        ->orWhereRaw("LOWER(COALESCE(description, '')) LIKE ? ESCAPE '!'", [$like])
                        ->orWhereRaw("LOWER(category) LIKE ? ESCAPE '!'", [$like]));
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

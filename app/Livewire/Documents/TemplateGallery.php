<?php

namespace App\Livewire\Documents;

use App\Documents\DocumentStore;
use App\Models\DocumentTemplate;
use App\Support\SignedIn;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Collection;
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
            $this->suggestedId = DocumentTemplate::query()->where('is_global', true)->get(['id', 'name'])
                ->first(fn (DocumentTemplate $template) => Str::slug($template->name) === $name)?->id;
            $this->show = $this->show || $this->suggestedId !== null;
        }
    }

    #[Computed]
    public function suggested(): ?DocumentTemplate
    {
        return $this->suggestedId === null ? null
            : DocumentTemplate::query()->where('is_global', true)->whereKey($this->suggestedId)->first();
    }

    #[On('open')]
    public function open(): void
    {
        $this->show = true;
    }

    public function close(): void
    {
        $this->show = false;
    }

    /** @return array<mixed> */
    #[Computed]
    public function categories(): array
    {
        return ['all', 'resume', 'proposal', 'notes', 'blog', 'general', 'report'];
    }

    /** @return Collection<int, DocumentTemplate> */
    #[Computed]
    public function templates(): Collection
    {
        $user = $this->actor();

        return DocumentTemplate::query()
            ->visibleTo($user)
            ->when($this->activeCategory !== 'all', fn ($q) => $q->where('category', $this->activeCategory))
            ->orderBy('is_global', 'desc')
            ->orderBy('name')
            ->get();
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

        $document = app(DocumentStore::class)->create($user, $template->name, $template->contentJson(), $attrs);

        $this->redirect(route('documents.edit', $document->uuid), navigate: true);
    }

    public function render(): View
    {
        return view('livewire.documents.template-gallery');
    }
}

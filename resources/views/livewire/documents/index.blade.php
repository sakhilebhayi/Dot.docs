<div class="page" x-data="{ renameTrigger: null, smartSaveTrigger: null }">
    <div class="page-head">
        <div>
            <h1 class="page-title">Documents</h1>
            <p class="page-lede">Folders and documents in {{ auth()->user()->currentTeam->name ?? 'your personal space' }}.</p>
        </div>
        <div class="toolbar">
            <button type="button" class="btn" wire:click="$set('showFolderModal', true)">New folder</button>
            <button type="button" class="btn" @click="$dispatch('open-template-gallery')">From a template</button>
            <button type="button" class="btn btn-primary"
                    @click="smartSaveTrigger = $el"
                    wire:click="openSmartSave">New document</button>
        </div>
    </div>

    {{-- Breadcrumbs: where in the tree this listing is standing. --}}
    <nav class="toolbar u-mb-4" aria-label="Folder path">
        {{-- aria-current marks where the listing stands: the root, or the last crumb. --}}
        @php
            $crumbs = $this->breadcrumbs;
        @endphp
        <button type="button" wire:click="openFolder(null)"
                class="btn btn-quiet btn-sm {{ ! $folderId ? 'is-current' : '' }}"
                @if (empty($crumbs)) aria-current="page" @endif>All documents</button>
        @foreach ($crumbs as $crumb)
            <span class="micro" aria-hidden="true">/</span>
            <button type="button" wire:click="openFolder({{ $crumb->id }})" class="btn btn-quiet btn-sm"
                    @if ($loop->last) aria-current="page" @endif>{{ $crumb->name() }}</button>
        @endforeach
    </nav>

    @livewire('documents.template-gallery', key('template-gallery'))

    <section class="panel" aria-labelledby="doc-filters">
        <div class="panel-head">
            <h2 class="section-title" id="doc-filters">Find</h2>
            <span class="micro">
                <x-shell.figure :value="$this->documents->total()" />&nbsp;listed
            </span>
        </div>
        <div class="panel-body">
            <div class="field-row">
                <label class="field-label" for="doc-search">Search titles and text</label>
                {{-- `?focus=search` is what the editor's ⌘K "Search documents"
                     row arrives with: without it that row landed on this page
                     with the cursor nowhere, which is the same thing "Open
                     another document" does. --}}
                <x-dot.filter-search id="doc-search" name="search" wire:model.live.debounce.300ms="search"
                       placeholder="A word you remember writing" label="Search titles and text"
                       :autofocus="request()->query('focus') === 'search' ? true : null" />
            </div>

            <div class="field-row">
                <span class="field-label" id="doc-scope">Scope</span>
                <div class="toolbar" role="group" aria-labelledby="doc-scope">
                    @foreach (['all' => 'All', 'mine' => 'Mine', 'shared' => 'Shared', 'team' => 'Team'] as $key => $label)
                        <button type="button" class="tag" wire:click="$set('filter', '{{ $key }}')"
                                aria-pressed="{{ $filter === $key ? 'true' : 'false' }}">{{ $label }}</button>
                    @endforeach
                </div>
            </div>

            @if ($this->availableTags->isNotEmpty())
                <div class="field-row">
                    <span class="field-label" id="doc-tags">Tags</span>
                    <div class="toolbar" role="group" aria-labelledby="doc-tags">
                        <button type="button" class="tag" wire:click="filterByTag(null)"
                                aria-pressed="{{ ! $tagId ? 'true' : 'false' }}">Any</button>
                        @foreach ($this->availableTags as $tag)
                            <button type="button" class="tag" wire:click="filterByTag({{ $tag->id }})"
                                    aria-pressed="{{ $tagId === $tag->id ? 'true' : 'false' }}">{{ $tag->name }}</button>
                        @endforeach
                    </div>
                </div>
            @endif
        </div>
    </section>

    @if ($this->subfolders->isNotEmpty() && ! $search && ! $tagId)
        <section class="panel" aria-labelledby="doc-folders">
            <div class="panel-head">
                <h2 class="section-title" id="doc-folders">Folders</h2>
            </div>
            {{-- Always in the page, only its words change, so the refusal is announced (R2-12). --}}
            <p class="field-error panel-body-error" role="alert">@error('folder'){{ $message }}@enderror</p>
            <ul class="list">
                @foreach ($this->subfolders as $folder)
                    <li class="list-row">
                        <button type="button" wire:click="openFolder({{ $folder->id }})"
                                class="btn btn-quiet u-grow u-start">
                            {{ $folder->name() }}
                        </button>
                        {{-- Each action names its folder (WCAG 2.4.6). --}}
                        <button type="button" class="btn btn-quiet btn-sm"
                                @click="renameTrigger = $el"
                                wire:click="startRenamingFolder({{ $folder->id }})">
                            Rename<span class="sr-only">: {{ $folder->name() }}</span>
                        </button>
                        <button type="button" class="btn btn-quiet btn-sm" wire:click="deleteFolder({{ $folder->id }})"
                                wire:confirm="Delete this folder? It has to be empty first — nothing inside is ever deleted with it.">
                            Delete<span class="sr-only">: {{ $folder->name() }}</span>
                        </button>
                    </li>
                @endforeach
            </ul>
        </section>
    @endif

    <section class="panel" aria-labelledby="doc-list">
        <div class="panel-head">
            <h2 class="section-title" id="doc-list">Documents</h2>
            <span wire:loading wire:target="search,filter,filterByTag" class="micro" aria-hidden="true">Filtering</span>
            {{-- The one announcement for the filters (WCAG 4.1.3): always in the page, so a new count or the
                 Filtering state is said when it changes. --}}
            <p class="sr-only" role="status" data-documents-status>
                <span wire:loading wire:target="search,filter,filterByTag">Filtering</span>
                <span wire:loading.remove wire:target="search,filter,filterByTag">{{ trans_choice(':count document listed|:count documents listed', $this->documents->total(), ['count' => number_format($this->documents->total())]) }}</span>
            </p>
        </div>

        @php
            /*
             * The empty state names what is ACTUALLY on, and offers a way out of
             * each of it.
             *
             * Three filters can be active independently — the search box, a tag
             * and the scope chips — so the sentence is composed from whichever
             * are, rather than assuming the search box is the only one that can
             * empty a list. The first pass interpolated $search into the
             * sentence whenever ANY filter was on, so filtering by a tag from a
             * rail link produced `Nothing here matches "".` and offered to clear
             * a search that was already empty, leaving the tag on with no way
             * out of this panel.
             */
            $scopeWords = ['mine' => 'Mine', 'shared' => 'Shared', 'team' => 'Team'];

            $activeFilters = [];

            if ($search !== '') {
                $activeFilters['search'] = '"'.$search.'"';
            }

            if ($tagId) {
                $activeFilters['tag'] = 'the tag "'.($this->availableTags->firstWhere('id', $tagId)?->name ?? 'you chose').'"';
            }

            if (isset($scopeWords[$filter])) {
                $activeFilters['scope'] = 'the '.$scopeWords[$filter].' scope';
            }
        @endphp

        @if ($this->documents->isEmpty() && $activeFilters !== [])
            <div class="empty">
                <p class="empty-line">Nothing here matches {{ \Illuminate\Support\Arr::join($activeFilters, ', ', ' and ') }}.</p>
                <div class="empty-actions">
                    @if (isset($activeFilters['search']))
                        <button type="button" class="btn" wire:click="$set('search', '')">Clear the search</button>
                    @endif
                    @if (isset($activeFilters['tag']))
                        <button type="button" class="btn" wire:click="filterByTag(null)">Clear the tag filter</button>
                    @endif
                    @if (isset($activeFilters['scope']))
                        <button type="button" class="btn" wire:click="$set('filter', 'all')">Show all documents</button>
                    @endif
                </div>
            </div>
        @elseif ($this->documents->isEmpty())
            {{-- One sentence, then what to do about it. No illustration, no
                 "No documents found." A third action, "Create with AI", is
                 deliberately absent: nothing in this application generates a
                 whole document from a prompt yet (App\Livewire\Documents\
                 AiAssistant works on a document that already exists), and an
                 action that does nothing is worse than an action that is not
                 there. It belongs to whichever task ships that capability.

                 A node holding only SUBFOLDERS says so rather than claiming
                 this is where you begin: it used to fall straight through to
                 the list branch below and render an empty <ul> with no sentence
                 and no action at all. --}}
            <div class="empty">
                <p class="empty-line">{{ $this->subfolders->isEmpty() ? 'Start with an idea.' : 'Nothing is filed here yet.' }}</p>
                <div class="empty-actions">
                    <button type="button" class="btn btn-primary"
                            @click="smartSaveTrigger = $el"
                            wire:click="openSmartSave">Blank document</button>
                    <button type="button" class="btn" @click="$dispatch('open-template-gallery')">Use a template</button>
                </div>
            </div>
        @else
            <ul class="list">
                @foreach ($this->documents as $doc)
                    <li>
                        <a href="{{ route('documents.edit', $doc->uuid) }}" class="list-row">
                            <span class="list-key">
                                {{ $doc->title ?: 'Untitled' }}
                                <span class="list-sub">Edited {{ $doc->updated_at->diffForHumans() }}@if ($doc->infodot_reference) &middot; <span title="InfoDot reference: paste it into InfoDot search to open this document">{{ $doc->infodot_reference }}</span>@endif</span>
                            </span>
                            @if ($doc->is_public)
                                <x-shell.status-word tone="good" word="Public" />
                            @endif
                            <span class="list-val">
                                <x-shell.figure :value="$doc->version" prefix="v" label="Version" />
                            </span>
                        </a>
                    </li>
                @endforeach
            </ul>

            <div class="panel-foot">
                @if ($this->documents->hasMorePages())
                    <div x-data="{
                            observer: null,
                            init() {
                                this.observer = new IntersectionObserver((entries) => { if (entries[0].isIntersecting) $wire.loadMore(); }, { rootMargin: '300px' });
                                this.observer.observe(this.$el);
                            },
                            destroy() { this.observer.disconnect(); },
                         }"></div>
                    <span class="micro" wire:loading wire:target="loadMore">Loading more</span>
                    <button type="button" class="btn btn-sm" wire:click="loadMore">Load more</button>
                @else
                    <span class="micro">All of them are listed</span>
                @endif
            </div>
        @endif
    </section>

    {{-- The gallery opens on ?gallery=1 at mount (see TemplateGallery::mount)
         and on this window event from the "From a template" button. --}}
    <div x-data @open-template-gallery.window="Livewire.dispatchTo('documents.template-gallery', 'open')"></div>

    {{-- Smart save (spec §5): one sheet asks what it is called, what kind of
         document it is, and where it goes. The old flow asked only for a name
         and filed the document wherever the reader happened to be standing,
         which made "put this somewhere else" a navigation job you had to do
         BEFORE you knew you wanted a document.

         Escape closes it and returns focus to the control that opened it, the
         same convention every other dialog in this product keeps. --}}
    @if ($showSmartSave)
        <div class="scrim" x-data x-trap.noscroll="true" wire:click.self="closeSmartSave" role="dialog" aria-modal="true" aria-labelledby="new-doc-title"
             x-on:keydown.escape.window="$wire.closeSmartSave(); smartSaveTrigger && smartSaveTrigger.focus()">
            <div class="sheet">
                <div class="sheet-head">
                    <h2 class="h-panel" id="new-doc-title">New document</h2>
                </div>
                <form wire:submit="createDocumentAtLocation">
                    <div class="sheet-body">
                        <div class="field-row">
                            <label class="field-label" for="new-doc-name">Title</label>
                            <input id="new-doc-name" wire:model="newDocumentName" type="text" class="field" autofocus
                                   placeholder="What is it about?" @error('newDocumentName') aria-invalid="true" aria-describedby="new-doc-name-error" @enderror />
                            <p class="field-error" id="new-doc-name-error" role="alert">@error('newDocumentName'){{ $message }}@enderror</p>
                        </div>

                        <div class="field-row">
                            <label class="field-label" for="new-doc-template">Start from</label>
                            <select id="new-doc-template" wire:model.live="newDocumentTemplateId" class="field" @error('newDocumentTemplateId') aria-invalid="true" aria-describedby="new-doc-template-error" @enderror>
                                <option value="">A blank document</option>
                                @foreach ($this->newDocumentTemplates as $template)
                                    <option value="{{ $template->id }}">{{ $template->name }}</option>
                                @endforeach
                            </select>
                            <p class="field-error" id="new-doc-template-error" role="alert">@error('newDocumentTemplateId'){{ $message }}@enderror</p>
                            @if ($this->newDocumentTemplate && ($this->newDocumentTemplate->jurisdictionLabel() || $this->newDocumentTemplate->notice))
                                <p class="field-hint">{{ collect([$this->newDocumentTemplate->jurisdictionLabel() ? 'Written for '.$this->newDocumentTemplate->jurisdictionLabel().'.' : null, $this->newDocumentTemplate->notice])->filter()->implode(' ') }}</p>
                            @endif
                        </div>

                        @include('documents._company-details', ['details' => $this->newDocumentCompanyDetails, 'id' => 'new-doc-company'])

                        {{-- The location field is a component of its own so a
                             later phase can add recents and favourites to what
                             it offers without touching this sheet — spec §5's
                             seam. It reports where it landed through the
                             `location-chosen` event. --}}
                        <livewire:documents.location-picker :current-folder-id="$newDocumentFolderId"
                                                           :key="'smart-save-location'" />
                    </div>
                    <div class="sheet-foot">
                        <button type="button" class="btn" wire:click="closeSmartSave">Cancel</button>
                        <button type="submit" class="btn btn-primary">Create the document</button>
                    </div>
                </form>
            </div>
        </div>
    @endif

    @if ($renamingFolderId)
        <div class="scrim" x-data x-trap.noscroll="true" wire:click.self="cancelRenamingFolder" role="dialog" aria-modal="true" aria-labelledby="rename-folder-title"
             x-on:keydown.escape.window="$wire.cancelRenamingFolder(); renameTrigger && renameTrigger.focus()">
            <div class="sheet">
                <div class="sheet-head">
                    <h2 class="h-panel" id="rename-folder-title">Rename the folder</h2>
                </div>
                <form wire:submit="renameFolder">
                    <div class="sheet-body">
                        <div class="field-row">
                            <label class="field-label" for="rename-folder-name">Folder name</label>
                            <input id="rename-folder-name" wire:model="renameFolderName" type="text" class="field" autofocus @error('renameFolderName') aria-invalid="true" aria-describedby="rename-folder-name-error" @enderror />
                            <p class="field-error" id="rename-folder-name-error" role="alert">@error('renameFolderName'){{ $message }}@enderror</p>
                        </div>
                    </div>
                    <div class="sheet-foot">
                        <button type="button" class="btn" wire:click="cancelRenamingFolder">Cancel</button>
                        <button type="submit" class="btn btn-primary">Rename it</button>
                    </div>
                </form>
            </div>
        </div>
    @endif

    @if ($showFolderModal)
        <div class="scrim" x-data x-trap.noscroll="true" x-on:keydown.escape.stop="$wire.set('showFolderModal', false)" wire:click.self="$set('showFolderModal', false)" role="dialog" aria-modal="true" aria-labelledby="new-folder-title">
            <div class="sheet">
                <div class="sheet-head">
                    <h2 class="h-panel" id="new-folder-title">
                        New folder @if ($this->currentFolder) in {{ $this->currentFolder->name() }} @endif
                    </h2>
                </div>
                <form wire:submit="createFolder">
                    <div class="sheet-body">
                        <div class="field-row">
                            <label class="field-label" for="new-folder-name">Folder name</label>
                            <input id="new-folder-name" wire:model="newFolderName" type="text" class="field" autofocus
                                   placeholder="What goes in it?" @error('newFolderName') aria-invalid="true" aria-describedby="new-folder-name-error" @enderror />
                            <p class="field-error" id="new-folder-name-error" role="alert">@error('newFolderName'){{ $message }}@enderror</p>
                        </div>
                    </div>
                    <div class="sheet-foot">
                        <button type="button" class="btn" wire:click="$set('showFolderModal', false)">Cancel</button>
                        <button type="submit" class="btn btn-primary">Create the folder</button>
                    </div>
                </form>
            </div>
        </div>
    @endif
</div>

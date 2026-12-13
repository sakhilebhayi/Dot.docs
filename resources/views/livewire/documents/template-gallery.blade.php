<div>
    @if ($show)
        <div class="scrim" x-data x-trap.noscroll="true" x-on:keydown.escape.stop="$wire.close()" role="dialog" aria-modal="true" aria-labelledby="gallery-title" wire:click.self="close">
            <div class="sheet sheet-wide gallery{{ $this->previewed ? ' is-previewing' : '' }}">
                <div class="sheet-head">
                    <h2 class="h-panel" id="gallery-title">Start from a template</h2>
                    <button type="button" class="btn btn-quiet btn-sm" wire:click="close">Close</button>
                </div>

                <div class="panel-head gallery-filters">
                    <x-dot.filter-search id="gallery-search" name="template-search" wire:model.live.debounce.250ms="search"
                           placeholder="Find a template" label="Find a template by name, description or category" />
                    <div class="toolbar" role="group" aria-label="Template categories">
                        @foreach ($this->categories as $cat)
                            <button type="button" class="tag" wire:click="$set('activeCategory', '{{ $cat }}')"
                                    aria-pressed="{{ $activeCategory === $cat ? 'true' : 'false' }}">{{ ucfirst($cat) }}</button>
                        @endforeach
                    </div>
                </div>

                <div class="gallery-body">
                    <div class="sheet-body u-p-0 gallery-list">
                        @if ($notice && ! $this->previewed)
                            <p class="note gallery-preview-note" role="status">{{ $notice }}</p>
                        @endif
                        @if ($this->companyDetails['values'] !== [] || $this->companyDetails['unreachable'])
                            <div class="panel-inset">
                                @include('documents._company-details', ['details' => $this->companyDetails, 'id' => 'gallery-company', 'hint' => 'Each template takes the details it uses. Anything missing is left as a placeholder in the document.'])
                            </div>
                        @endif
                        @if ($this->suggested)
                            <ul class="list" aria-label="Suggested for your process step">
                                @include('documents._template-row', ['template' => $this->suggested, 'key' => 'suggested', 'note' => 'Suggested for the process step you came from.'])
                            </ul>
                        @endif
                        @if (trim($search) === '' && $activeCategory === 'all' && $this->forYourBusiness->isNotEmpty())
                            @php $journey = $this->journey; @endphp
                            <h3 class="list-heading" id="gallery-for-you">For your business</h3>
                            <p class="list-heading-why" id="gallery-for-you-why">
                                Your business is in the {{ $journey['stage_name'] }} stage on InfoDot{{ $journey['level'] && $journey['level_name'] ? ', level '.$journey['level'].': '.$journey['level_name'] : '' }}.
                                These templates are made for {{ Str::lcfirst(rtrim(\App\Services\InfoDot\CompanyJourney::STAGES[$journey['stage']], '.')) }}.
                            </p>
                            <ul class="list" aria-labelledby="gallery-for-you" aria-describedby="gallery-for-you-why">
                                @foreach ($this->forYourBusiness as $template)
                                    @include('documents._template-row', ['template' => $template, 'key' => 'for-you'])
                                @endforeach
                            </ul>
                        @endif
                        @if (trim($search) === '' && $activeCategory === 'all' && $this->recent->isNotEmpty())
                            <h3 class="list-heading" id="gallery-recent">Recently used</h3>
                            <ul class="list" aria-labelledby="gallery-recent">
                                @foreach ($this->recent as $template)
                                    @include('documents._template-row', ['template' => $template, 'key' => 'recent'])
                                @endforeach
                            </ul>
                        @endif
                        @if ($this->templates->isEmpty())
                            <div class="empty">
                                <p class="empty-line">
                                    @if (trim($search) !== '' && $activeCategory !== 'all')
                                        No {{ $activeCategory }} template matches “{{ Str::limit(trim($search), 40) }}”.
                                    @elseif (trim($search) !== '')
                                        No template matches “{{ Str::limit(trim($search), 40) }}”.
                                    @else
                                        Nothing filed under {{ $activeCategory }} yet.
                                    @endif
                                </p>
                                @if (trim($search) !== '')
                                    <button type="button" class="btn" wire:click="$set('search', '')">Clear the search</button>
                                @endif
                                @if ($activeCategory !== 'all')
                                    <button type="button" class="btn" wire:click="$set('activeCategory', 'all')">Show every category</button>
                                @endif
                            </div>
                        @else
                            @php $headed = trim($search) === '' && $activeCategory === 'all' && ($this->recent->isNotEmpty() || $this->forYourBusiness->isNotEmpty()); @endphp
                            @if ($headed)
                                <h3 class="list-heading" id="gallery-all">Every template</h3>
                            @endif
                            <ul class="list" @if ($headed) aria-labelledby="gallery-all" @else aria-label="Templates" @endif>
                                @foreach ($this->templates as $template)
                                    @include('documents._template-row', ['template' => $template, 'key' => 'all'])
                                @endforeach
                            </ul>
                        @endif
                    </div>

                    @if ($previewed = $this->previewed)
                        @php
                            $canManage = $this->canManage($previewed);
                            $copyTarget = $previewed->is_global ? $this->copyTarget($previewed) : null;
                        @endphp
                        <section class="gallery-preview" aria-labelledby="gallery-preview-title" wire:key="preview-{{ $previewed->id }}">
                            <div class="gallery-preview-head">
                                <div class="gallery-preview-name">
                                    <h3 class="h-panel" id="gallery-preview-title">{{ $previewed->name }}</h3>
                                    @if ($previewed->jurisdictionLabel() || $previewed->notice)
                                        <p class="micro">{{ collect([$previewed->jurisdictionLabel(), $previewed->notice])->filter()->implode(' · ') }}</p>
                                    @endif
                                </div>
                                <button type="button" class="btn btn-quiet btn-sm" wire:click="closePreview">Back to the list</button>
                                @if ($copyTarget)
                                    <button type="button" class="btn btn-sm" wire:click="copyToCompany({{ $previewed->id }})" wire:loading.attr="disabled">Copy for {{ $copyTarget->name }}</button>
                                @endif
                                @if ($canManage && $editingId !== $previewed->id && $confirmingDeleteId !== $previewed->id)
                                    <button type="button" class="btn btn-sm" wire:click="startEditing({{ $previewed->id }})">Edit details</button>
                                    <button type="button" class="btn btn-quiet btn-sm" wire:click="askToDelete({{ $previewed->id }})">Delete</button>
                                @endif
                                <button type="button" class="btn btn-sm btn-primary" wire:click="useTemplate({{ $previewed->id }})" wire:loading.attr="disabled">Use it</button>
                            </div>

                            @if ($notice)
                                <p class="note gallery-preview-note" role="status">{{ $notice }}</p>
                            @endif

                            @if ($canManage && $editingId === $previewed->id)
                                <form class="gallery-preview-edit" wire:submit="saveDetails" aria-label="Edit the template's details">
                                    <div class="field-row u-mt-0">
                                        <label class="field-label" for="tpl-edit-name">Template name</label>
                                        <input id="tpl-edit-name" wire:model="editName" type="text" class="field" maxlength="255" @error('editName') aria-invalid="true" aria-describedby="tpl-edit-name-error" @enderror />
                                        <p class="field-error" id="tpl-edit-name-error" role="alert">@error('editName'){{ $message }}@enderror</p>
                                    </div>
                                    <div class="field-row">
                                        <label class="field-label" for="tpl-edit-category">Category</label>
                                        <select id="tpl-edit-category" wire:model="editCategory" class="field">
                                            @foreach (\App\Models\DocumentTemplate::CATEGORIES as $cat)
                                                <option value="{{ $cat }}">{{ ucfirst($cat) }}</option>
                                            @endforeach
                                        </select>
                                    </div>
                                    <div class="field-row">
                                        <label class="field-label" for="tpl-edit-description">Description</label>
                                        <textarea id="tpl-edit-description" wire:model="editDescription" rows="2" class="field" maxlength="500"
                                                  placeholder="When would somebody reach for this one?" @error('editDescription') aria-invalid="true" aria-describedby="tpl-edit-description-error" @enderror></textarea>
                                        <p class="field-error" id="tpl-edit-description-error" role="alert">@error('editDescription'){{ $message }}@enderror</p>
                                    </div>
                                    <div class="gallery-preview-edit-actions">
                                        <button type="submit" class="btn btn-sm">Save details</button>
                                        <button type="button" class="btn btn-quiet btn-sm" wire:click="cancelEditing">Cancel</button>
                                    </div>
                                </form>
                            @endif

                            @if ($canManage && $confirmingDeleteId === $previewed->id)
                                <div class="note gallery-preview-note" role="alertdialog" aria-labelledby="tpl-delete-question">
                                    <span id="tpl-delete-question">Delete “{{ $previewed->name }}” for everyone who uses it? Documents already made from it stay as they are.</span>
                                    <button type="button" class="btn btn-sm btn-danger" wire:click="deleteTemplate">Delete it</button>
                                    <button type="button" class="btn btn-quiet btn-sm" wire:click="cancelDelete">Keep it</button>
                                </div>
                            @endif

                            <iframe class="gallery-preview-frame" src="{{ route('templates.preview', $previewed->id) }}"
                                    title="Preview of {{ $previewed->name }}" loading="lazy"></iframe>
                        </section>
                    @endif
                </div>
            </div>
        </div>
    @endif
</div>

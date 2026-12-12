<div>
    @if ($show)
        <div class="scrim" x-data x-trap.noscroll="true" x-on:keydown.escape.stop="$wire.close()" role="dialog" aria-modal="true" aria-labelledby="gallery-title" wire:click.self="close">
            <div class="sheet sheet-wide">
                <div class="sheet-head">
                    <h2 class="h-panel" id="gallery-title">Start from a template</h2>
                    <button type="button" class="btn btn-quiet btn-sm" wire:click="close">Close</button>
                </div>

                <div class="panel-head" role="group" aria-label="Template categories">
                    <div class="toolbar">
                        @foreach ($this->categories as $cat)
                            <button type="button" class="tag" wire:click="$set('activeCategory', '{{ $cat }}')"
                                    aria-pressed="{{ $activeCategory === $cat ? 'true' : 'false' }}">{{ ucfirst($cat) }}</button>
                        @endforeach
                    </div>
                </div>

                <div class="sheet-body u-p-0">
                    @if ($this->companyDetails['values'] !== [] || $this->companyDetails['unreachable'])
                        <div class="panel-inset">
                            @include('documents._company-details', ['details' => $this->companyDetails, 'id' => 'gallery-company', 'hint' => 'Each template takes the details it uses. Anything missing is left as a placeholder in the document.'])
                        </div>
                    @endif
                    @if ($this->suggested)
                        <ul class="list" aria-label="Suggested for your process step">
                            <li class="list-row">
                                <span class="list-key">
                                    {{ $this->suggested->name }}
                                    <span class="list-sub">Suggested for the process step you came from.</span>
                                    @if ($this->suggested->jurisdictionLabel() || $this->suggested->notice)
                                        <span class="list-sub">{{ collect([$this->suggested->jurisdictionLabel(), $this->suggested->notice])->filter()->implode(' · ') }}</span>
                                    @endif
                                </span>
                                <span class="list-val">{{ ucfirst($this->suggested->category) }}</span>
                                <button type="button" class="btn btn-sm btn-primary"
                                        wire:click="useTemplate({{ $this->suggested->id }})" wire:loading.attr="disabled">
                                    Use it
                                </button>
                            </li>
                        </ul>
                    @endif
                    @if ($this->templates->isEmpty())
                        <div class="empty">
                            <p class="empty-line">Nothing filed under {{ $activeCategory }} yet.</p>
                            <button type="button" class="btn" wire:click="$set('activeCategory', 'all')">Show every template</button>
                        </div>
                    @else
                        <ul class="list">
                            @foreach ($this->templates as $template)
                                <li class="list-row">
                                    <span class="list-key">
                                        {{ $template->name }}
                                        <span class="list-sub">
                                            {{ $template->description ?: Str::limit(strip_tags($template->content), 120) }}
                                        </span>
                                        @if ($template->jurisdictionLabel() || $template->notice)
                                            <span class="list-sub">{{ collect([$template->jurisdictionLabel(), $template->notice])->filter()->implode(' · ') }}</span>
                                        @endif
                                    </span>
                                    <span class="list-val">{{ ucfirst($template->category) }}</span>
                                    @if ($template->is_global)
                                        <x-shell.status-word tone="good" word="Built in" />
                                    @endif
                                    <button type="button" class="btn btn-sm btn-primary"
                                            wire:click="useTemplate({{ $template->id }})" wire:loading.attr="disabled">
                                        Use it
                                    </button>
                                </li>
                            @endforeach
                        </ul>
                    @endif
                </div>
            </div>
        </div>
    @endif
</div>

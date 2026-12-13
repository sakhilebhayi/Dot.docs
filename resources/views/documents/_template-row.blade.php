{{--
  One template in the gallery (T5): name, a line about it, the place it is written for and its notice, its category,
  Built in for the official set, then Preview and Use it. Shared by the suggested, recently used and full lists.
  $note: an optional line said first under the name (why this template is shown here).
--}}
<li class="list-row{{ $previewId === $template->id ? ' is-previewed' : '' }}" wire:key="{{ $key }}-{{ $template->id }}">
    <span class="list-key">
        {{ $template->name }}
        @if (! empty($note))
            <span class="list-sub">{{ $note }}</span>
        @endif
        <span class="list-sub">{{ $template->description ?: Str::limit(strip_tags((string) $template->content), 120) }}</span>
        @if ($template->jurisdictionLabel() || $template->notice)
            <span class="list-sub">{{ collect([$template->jurisdictionLabel(), $template->notice])->filter()->implode(' · ') }}</span>
        @endif
    </span>
    <span class="list-val">{{ ucfirst($template->category) }}</span>
    @if ($template->is_global)
        <x-shell.status-word tone="good" word="Built in" />
    @elseif ($template->team_id !== null)
        <x-shell.status-word tone="idle" word="Company's own" />
    @else
        <x-shell.status-word tone="idle" word="Yours" />
    @endif
    <span class="template-row-actions">
        <button type="button" class="btn btn-sm" wire:click="preview({{ $template->id }})"
                aria-pressed="{{ $previewId === $template->id ? 'true' : 'false' }}"
                aria-label="Preview {{ $template->name }}">Preview</button>
        <button type="button" class="btn btn-sm btn-primary"
                wire:click="useTemplate({{ $template->id }})" wire:loading.attr="disabled"
                aria-label="Use it: {{ $template->name }}">Use it</button>
    </span>
</li>

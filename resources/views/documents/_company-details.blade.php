{{-- The business details a new document would be filled with (W3), and the box that says whether to.
     $details: CompanyVariables::for() (values already narrowed to what the template uses), $id: a unique id prefix, $hint: optional line under the values. --}}
@if ($details['values'] !== [])
    <div class="field-row">
        <label class="field-check" for="{{ $id }}-fill">
            <input id="{{ $id }}-fill" type="checkbox" class="field-box" wire:model.live="fillCompanyDetails" aria-describedby="{{ $id }}-values" />
            <span>{{ $details['from_infodot'] ? 'Fill in my business details from InfoDot' : 'Fill in my business details from the brand' }}</span>
        </label>
        <dl class="company-card" id="{{ $id }}-values">
            @foreach ($details['values'] as $key => $value)
                <dt>{{ \App\Services\InfoDot\CompanyVariables::LABELS[$key] ?? $key }}</dt>
                <dd>{{ \Illuminate\Support\Str::limit($value, 140) }}</dd>
            @endforeach
        </dl>
        <p class="field-hint">{{ $hint ?? 'Anything missing is left as a placeholder in the document.' }}</p>
    </div>
@elseif ($details['unreachable'])
    <p class="field-hint">InfoDot could not be reached, so your business details stay as placeholders you can fill in.</p>
@endif

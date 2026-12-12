<?php

namespace App\Livewire\Company;

use App\Audit\AuditLogger;
use App\Brand\Brand;
use App\Models\BrandKit;
use App\Models\Team;
use App\Models\User;
use App\Services\InfoDot\CompanyCard;
use App\Styles\StyleEngine;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Title;
use Livewire\Component;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;
use Livewire\WithFileUploads;

/**
 * The company's brand kit (R2-3c / F-13): what its documents look like when they use it (App\Brand\Brand).
 * Everyone in the company may see it; its owner and admins may change it.
 */
#[Title('Brand')]
class BrandKitManager extends Component
{
    use WithFileUploads;

    public string $name = '';

    public string $headingColour = '#1f2023';

    public string $accentColour = '#8a6d05';

    public string $headingFont = '';

    public string $bodyFont = '';

    public string $address = '';

    public string $phone = '';

    public string $email = '';

    public string $website = '';

    public string $registration = '';

    public string $vat = '';

    public string $footerText = '';

    public string $disclaimer = '';

    public string $defaultStyle = '';

    /** @var TemporaryUploadedFile|null */
    public $logo = null;

    public bool $hasLogo = false;

    public string $notice = '';

    /** The company this page was opened for: a save never lands on another one (a team switched in another tab). */
    #[Locked]
    public int $teamId = 0;

    /**
     * The InfoDot logo "Use these details" fetched, checked and stored under this company's brand folder, shown in the
     * preview and only pointed at by the kit when the person saves. Null when none is staged.
     */
    #[Locked]
    public ?string $stagedLogoPath = null;

    /**
     * The fields "Use these details" filled, named in the audit row when the brand is saved. Names only, never values.
     *
     * @var list<string>
     */
    #[Locked]
    public array $filledFromInfoDot = [];

    /** Brand field => [company card key, longest value the field takes]. */
    private const FROM_CARD = [
        'name' => ['company_name', 120],
        'address' => ['company_address', 200],
        'phone' => ['company_phone', 40],
        'email' => ['company_email', 120],
        'website' => ['company_website', 200],
        'registration' => ['company_registration', 40],
        'vat' => ['company_vat', 20],
    ];

    /** @var array<string, string> what each field is called in the InfoDot panel */
    private const FIELD_LABELS = [
        'name' => 'Name', 'address' => 'Address', 'phone' => 'Phone', 'email' => 'Email', 'website' => 'Website',
        'registration' => 'Registration number', 'vat' => 'VAT number',
    ];

    public function mount(): void
    {
        $team = $this->team();
        $this->teamId = $team->id;
        $kit = Brand::forTeam($team);
        $this->name = $kit->name ?? $team->name;

        if ($kit !== null) {
            $this->headingColour = $kit->colours['heading'] ?? $this->headingColour;
            $this->accentColour = $kit->colours['accent'] ?? $this->accentColour;
            $this->headingFont = $kit->fonts['heading'] ?? '';
            $this->bodyFont = $kit->fonts['body'] ?? '';
            foreach (['address', 'phone', 'email', 'website', 'registration', 'vat'] as $field) {
                $this->{$field} = (string) ($kit->contact[$field] ?? '');
            }
            $this->footerText = (string) ($kit->footer['text'] ?? '');
            $this->disclaimer = (string) $kit->disclaimer;
            $this->defaultStyle = (string) $kit->default_style_key;
            $this->hasLogo = Brand::logoPath($kit) !== null;
        }
    }

    public function canEdit(): bool
    {
        /** @var User $user */
        $user = auth()->user();
        $team = $this->team();

        return $user->ownsTeam($team) || $user->hasTeamRole($team, 'admin');
    }

    public function save(): void
    {
        abort_unless($this->canEdit(), 403);

        $this->validate([
            'name' => ['required', 'string', 'max:120'],
            'headingColour' => ['required', 'regex:/^#[0-9a-fA-F]{6}$/'],
            'accentColour' => ['required', 'regex:/^#[0-9a-fA-F]{6}$/'],
            'headingFont' => ['nullable', Rule::in(Brand::FONTS)],
            'bodyFont' => ['nullable', Rule::in(Brand::FONTS)],
            'address' => ['nullable', 'string', 'max:200'],
            'phone' => ['nullable', 'string', 'max:40'],
            'email' => ['nullable', 'email', 'max:120'],
            'website' => ['nullable', 'url:https,http', 'max:200'],
            'registration' => ['nullable', 'string', 'max:40'],
            'vat' => ['nullable', 'string', 'max:20'],
            'footerText' => ['nullable', 'string', 'max:200'],
            'disclaimer' => ['nullable', 'string', 'max:1000'],
            'defaultStyle' => ['nullable', Rule::in(StyleEngine::systemKeys())],
            'logo' => ['nullable', 'image', 'mimes:png,jpg,jpeg,webp', 'max:1024'],
        ], [
            'headingColour.regex' => 'Use a colour like #1f2023.',
            'accentColour.regex' => 'Use a colour like #8a6d05.',
        ]);

        // Read on white paper by everyone: a pale brand colour is refused, not printed unreadable.
        foreach (['headingColour' => 'Headings', 'accentColour' => 'The accent'] as $field => $what) {
            $ratio = Brand::contrastOnWhite($this->{$field});
            if ($ratio < Brand::MIN_CONTRAST) {
                throw ValidationException::withMessages([$field => "{$what} would be hard to read on white paper ({$ratio}:1; it needs ".Brand::MIN_CONTRAST.':1). Choose a darker shade.']);
            }
        }

        $team = $this->team();
        $kit = BrandKit::firstOrNew(['team_id' => $team->id]);

        $replacedLogo = null;
        $logoFromInfoDot = false;
        if ($this->logo instanceof TemporaryUploadedFile) {
            $replacedLogo = $kit->logo_path;
            $path = 'brand/'.$team->id.'/logo-'.Str::random(16).'.'.$this->logo->extension();
            Storage::disk(Brand::LOGO_DISK)->put($path, (string) file_get_contents($this->logo->getRealPath()));
            $kit->logo_path = $path;
        } elseif ($this->stagedLogo() !== null && Brand::logoPath($kit) === null) {
            // The logo the person saw in the preview. Never over a logo the kit already has.
            $kit->logo_path = $this->stagedLogo();
            $logoFromInfoDot = true;
        }

        $kit->fill([
            'name' => trim($this->name),
            'colours' => ['heading' => strtolower($this->headingColour), 'accent' => strtolower($this->accentColour)],
            'fonts' => array_filter(['heading' => $this->headingFont, 'body' => $this->bodyFont]),
            'contact' => array_filter([
                'address' => trim($this->address), 'phone' => trim($this->phone),
                'email' => trim($this->email), 'website' => trim($this->website),
                'registration' => trim($this->registration), 'vat' => trim($this->vat),
            ]),
            'footer' => ['text' => trim($this->footerText)],
            'disclaimer' => trim($this->disclaimer) ?: null,
            'default_style_key' => $this->defaultStyle ?: null,
            'letterhead' => ['show' => true],
        ])->save();

        // Only once the kit points at the new logo: the old file goes, and so does Livewire's temporary copy.
        if ($this->logo instanceof TemporaryUploadedFile) {
            if ($replacedLogo && $replacedLogo !== $kit->logo_path) {
                Storage::disk(Brand::LOGO_DISK)->delete($replacedLogo);
            }
            $this->logo->delete();
            $this->logo = null;
            $this->hasLogo = true;
        }

        if ($logoFromInfoDot) {
            $this->stagedLogoPath = null;
        } else {
            $this->discardStagedLogo();
        }

        $fromInfoDot = array_values(array_unique(array_merge($this->filledFromInfoDot, $logoFromInfoDot ? ['logo'] : [])));
        app(AuditLogger::class)->record('brand.updated', $kit, $fromInfoDot !== [] ? ['from_infodot' => $fromInfoDot] : []);
        $this->filledFromInfoDot = [];
        $this->hasLogo = Brand::logoPath($kit) !== null;
        $this->notice = 'Saved. Documents that use the company brand show it now; new documents use it from the start.';
    }

    /** The staged InfoDot logo's path, only while it is a file in this company's own brand folder. */
    private function stagedLogo(): ?string
    {
        $path = $this->stagedLogoPath;

        return $path !== null && str_starts_with($path, 'brand/'.$this->teamId.'/') && ! str_contains($path, '..')
            && Storage::disk(Brand::LOGO_DISK)->exists($path) ? $path : null;
    }

    /** A staged logo that will not be used (an upload or another fetch replaced it, or the kit has one): its file goes. */
    private function discardStagedLogo(): void
    {
        if ($this->stagedLogo() !== null) {
            Storage::disk(Brand::LOGO_DISK)->delete((string) $this->stagedLogo());
        }
        $this->stagedLogoPath = null;
    }

    /**
     * What the InfoDot business profile would fill: only fields that are empty here now, and only values this page
     * would accept on Save. For the owner and admins only; anyone else is never shown the profile.
     *
     * @return array{values: array<string, string>, labels: array<string, string>, logo: bool, unreachable: bool}
     */
    #[Computed]
    public function fromInfoDot(): array
    {
        $none = ['values' => [], 'labels' => [], 'logo' => false, 'unreachable' => false];

        if (! $this->canEdit()) {
            return $none;
        }

        /** @var User $user */
        $user = auth()->user();
        $team = $this->team();
        $card = app(CompanyCard::class)->read($user, $team);

        if ($card === null) {
            return ['unreachable' => true] + $none;
        }

        $kit = Brand::forTeam($team);
        $values = [];

        foreach (self::FROM_CARD as $field => [$key, $max]) {
            $value = self::acceptable($field, (string) ($card[$key] ?? ''), $max);
            $empty = $field === 'name'
                ? trim((string) $kit?->name) === '' && in_array(trim($this->name), ['', $team->name], true)
                : trim($this->{$field}) === '';

            if ($value !== null && $empty) {
                $values[$field] = $value;
            }
        }

        $logo = ($card['has_logo'] ?? false) === true && ! $this->hasLogo && $this->logo === null && $this->stagedLogoPath === null;

        return [
            'values' => $values,
            'labels' => array_intersect_key(self::FIELD_LABELS, $values),
            'logo' => $logo,
            'unreachable' => false,
        ];
    }

    /** "Use these details": the empty fields take the InfoDot values and the logo is staged. Nothing is saved until Save. */
    public function useInfoDotDetails(): void
    {
        abort_unless($this->canEdit(), 403);

        $fill = $this->fromInfoDot();
        foreach ($fill['values'] as $field => $value) {
            $this->{$field} = $value;
        }
        $logoMissed = false;
        if ($fill['logo']) {
            // Fetched and checked now, so the person sees it in the preview before anything is saved.
            /** @var User $user */
            $user = auth()->user();
            $fetched = app(CompanyCard::class)->logo($user, $this->team());
            if ($fetched !== null) {
                $this->discardStagedLogo();
                $path = 'brand/'.$this->teamId.'/logo-'.Str::random(16).'.'.$fetched['extension'];
                Storage::disk(Brand::LOGO_DISK)->put($path, $fetched['bytes']);
                $this->stagedLogoPath = $path;
            } else {
                $logoMissed = true;
            }
        }

        $this->filledFromInfoDot = array_values(array_unique(array_merge($this->filledFromInfoDot, array_keys($fill['values']))));
        unset($this->fromInfoDot);
        $this->notice = match (true) {
            $fill['values'] === [] && ! $fill['logo'] => 'Nothing to fill: every field already has a value.',
            $fill['values'] === [] && $logoMissed => 'The InfoDot logo could not be fetched. Upload it here instead.',
            default => 'Filled from your InfoDot business profile. Check the details and the preview, then save the brand.'
                .($logoMissed ? ' The logo could not be fetched, so upload it here instead.' : ''),
        };
    }

    /** The staged logo as a data: URI for the preview (the CSP allows data: images), or null. */
    private function stagedLogoData(): ?string
    {
        $path = $this->stagedLogo();
        if ($path === null) {
            return null;
        }

        $bytes = (string) Storage::disk(Brand::LOGO_DISK)->get($path);
        $type = (new \finfo(FILEINFO_MIME_TYPE))->buffer($bytes);

        return isset(CompanyCard::LOGO_TYPES[$type]) ? 'data:'.$type.';base64,'.base64_encode($bytes) : null;
    }

    /** A value this page would accept for the field, or null. A website without a scheme gets https://. */
    private static function acceptable(string $field, string $value, int $max): ?string
    {
        $value = trim($value);

        if ($field === 'website' && $value !== '' && preg_match('#^https?://#i', $value) !== 1) {
            $value = 'https://'.$value;
        }

        $ok = match (true) {
            $value === '', mb_strlen($value) > $max => false,
            $field === 'email' => filter_var($value, FILTER_VALIDATE_EMAIL) !== false,
            $field === 'website' => filter_var($value, FILTER_VALIDATE_URL) !== false,
            default => true,
        };

        return $ok ? $value : null;
    }

    public function removeLogo(): void
    {
        abort_unless($this->canEdit(), 403);

        $kit = Brand::forTeam($this->team());
        if ($kit !== null && $kit->logo_path) {
            Storage::disk(Brand::LOGO_DISK)->delete($kit->logo_path);
            $kit->forceFill(['logo_path' => null])->save();
            app(AuditLogger::class)->record('brand.updated', $kit, ['logo' => 'removed']);
        }
        $this->discardStagedLogo();
        $this->hasLogo = false;
        $this->notice = 'Logo removed.';
    }

    private function team(): Team
    {
        /** @var User $user */
        $user = auth()->user();
        $team = $user->currentTeam;
        abort_unless($team instanceof Team, 404);
        // Opened for one company, now standing in another: reload rather than write across.
        abort_if($this->teamId !== 0 && $this->teamId !== $team->id, 409, 'You switched company. Reload the page.');

        return $team;
    }

    /** The upload is checked the moment it arrives (R2-3c review): a wrong file never reaches the preview. */
    public function updatedLogo(): void
    {
        if (! $this->canEdit()) {
            $this->reset('logo');
            abort(403);
        }

        try {
            $this->validateOnly('logo', ['logo' => ['nullable', 'image', 'mimes:png,jpg,jpeg,webp', 'max:1024']]);
        } catch (ValidationException $e) {
            $this->reset('logo');
            throw $e;
        }

        // The person chose their own file: the staged InfoDot logo is no longer wanted.
        $this->discardStagedLogo();
    }

    public function render(): View
    {
        return view('livewire.company.brand-kit-manager', [
            'fonts' => Brand::FONTS,
            'styles' => StyleEngine::systemKeys(),
            'canEdit' => $this->canEdit(),
            'teamName' => $this->team()->name,
            'contactLine' => Brand::contactLineFrom([
                'address' => $this->address, 'phone' => $this->phone, 'email' => $this->email,
                'website' => $this->website, 'registration' => $this->registration, 'vat' => $this->vat,
            ]),
            'stagedLogoData' => $this->stagedLogoData(),
            // Only validated values reach the preview's inline styles: what is typed is not trusted until saved.
            'previewHeading' => Brand::isColour($this->headingColour) ? $this->headingColour : '#1f2023',
            'previewAccent' => Brand::isColour($this->accentColour) ? $this->accentColour : '#8a6d05',
            'previewHeadingFont' => in_array($this->headingFont, Brand::FONTS, true) ? $this->headingFont : null,
            'previewBodyFont' => in_array($this->bodyFont, Brand::FONTS, true) ? $this->bodyFont : null,
            'previewFonts' => array_values(array_filter([$this->headingFont, $this->bodyFont], fn ($f) => in_array($f, Brand::FONTS, true))),
        ])->layout('layouts.app');
    }
}

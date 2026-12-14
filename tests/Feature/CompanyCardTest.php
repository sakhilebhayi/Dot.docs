<?php

namespace Tests\Feature;

use App\Brand\Brand;
use App\Documents\Export\DocxExporter;
use App\Files\FilesService;
use App\Livewire\Company\BrandKitManager;
use App\Livewire\Documents\Index;
use App\Livewire\Documents\TemplateGallery;
use App\Models\AuditLog;
use App\Models\BrandKit;
use App\Models\Document;
use App\Models\DocumentTemplate;
use App\Models\Team;
use App\Models\User;
use App\Print\PrintRenderer;
use App\Services\InfoDot\CompanyCard;
use App\Services\InfoDot\CompanyVariables;
use App\Styles\StyleEngine;
use Database\Seeders\DocumentStyleSeeder;
use Database\Seeders\DocumentTemplateSeeder;
use Dot\Connect\Tests\Support\FakeHub;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Livewire\Features\SupportFileUploads\FileUploadConfiguration;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * W3, the company card: a business's InfoDot profile fills empty brand kit fields and the company details of documents
 * made from templates. Only the nine allowed facts ever leave CompanyCard, only for a company the person belongs to and
 * may use here, never over a value already there, and never when InfoDot cannot be asked.
 */
class CompanyCardTest extends TestCase
{
    use RefreshDatabase;

    private const COMPANY = '11111111-1111-4111-8111-111111111111';

    private const OTHER_COMPANY = '55555555-5555-4555-8555-555555555555';

    private const PERSON = '22222222-2222-4222-8222-222222222222';

    private FakeHub $hub;

    private Team $team;

    private User $owner;

    /** @var (\Closure(Request): mixed)|null what InfoDot's logo endpoint answers; null leaves it to FakeHub (a 404) */
    private ?\Closure $logo = null;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        Storage::fake('local');
        $this->seed(DocumentStyleSeeder::class);

        config([
            'ecosystem.infodot.entitlement_check' => false,
            'dotconnect.enabled' => true,
            'dotconnect.platform' => 'docs',
            'dotconnect.hub' => FakeHub::URL,
            'dotconnect.secret' => Str::random(40),
        ]);

        // Registered before FakeHub so it is asked first; returning null hands the request on.
        Http::fake(fn (Request $request) => $this->logo !== null && str_ends_with((string) parse_url($request->url(), PHP_URL_PATH), '/logo')
            ? ($this->logo)($request)
            : null);
        $this->hub = (new FakeHub)->install();

        $this->owner = User::factory()->withPersonalTeam()->create(['infodot_user_uuid' => self::PERSON]);
        $this->team = Team::factory()->create(['user_id' => $this->owner->id, 'personal_team' => false, 'name' => 'Northwind', 'infodot_team_uuid' => self::COMPANY]);
        $this->owner->forceFill(['current_team_id' => $this->team->id])->save();

        $this->says([$this->company(self::COMPANY, 'Northwind', $this->profile())]);
    }

    /** @return array<string, mixed> */
    private function profile(array $overrides = []): array
    {
        return array_merge([
            'trading_name' => 'Northwind Traders',
            'business_type' => 'private_company',
            'industry' => 'Mining services',
            'registration_number' => '2019/123456/07',
            'registration_country' => 'ZA-SECRET-COUNTRY',
            'vat_number' => '4123456789',
            'billing_country' => 'ZA-SECRET-BILLING',
            'location' => '12 Long Street, Cape Town',
            'website' => 'northwind.example',
            'contact_email' => 'hello@northwind.example',
            'contact_phone' => '021 555 0101',
            'description' => 'We service mining equipment in the Western Cape.',
            'logo' => ['updated_at' => '2026-12-01T10:00:00+02:00'],
        ], $overrides);
    }

    /** @return array<string, mixed> */
    private function company(string $uuid, string $name, array $profile, bool $allowed = true): array
    {
        return ['uuid' => $uuid, 'name' => $name, 'personal' => false, 'role' => 'owner', 'infodot_role' => 'owner',
            'access' => ['allowed' => $allowed, 'reason' => $allowed ? null : 'not_activated'], 'profile' => $profile];
    }

    /** @param  list<array<string, mixed>>  $companies */
    private function says(array $companies): void
    {
        $this->hub->people[self::PERSON] = [
            'contract' => 1, 'platform' => 'docs',
            'person' => ['uuid' => self::PERSON, 'status' => 'active', 'name' => 'Olu'],
            'active_company_uuid' => self::COMPANY,
            'companies' => $companies,
        ];
        Cache::flush();
    }

    private function card(): CompanyCard
    {
        return app(CompanyCard::class);
    }

    private function png(int $width = 40): string
    {
        $image = imagecreatetruecolor($width, 20);
        ob_start();
        imagepng($image);

        return (string) ob_get_clean();
    }

    // ---- the card --------------------------------------------------------------------------------

    public function test_the_card_holds_only_the_allowed_fields(): void
    {
        $card = $this->card()->for($this->owner, $this->team);

        $this->assertSame([
            'company_name' => 'Northwind Traders',
            'company_description' => 'We service mining equipment in the Western Cape.',
            'company_address' => '12 Long Street, Cape Town',
            'company_phone' => '021 555 0101',
            'company_email' => 'hello@northwind.example',
            'company_website' => 'northwind.example',
            'company_registration' => '2019/123456/07',
            'company_vat' => '4123456789',
            'has_logo' => true,
        ], $card);

        $everything = (string) json_encode($card);
        foreach (['Mining services', 'private_company', 'ZA-SECRET-COUNTRY', 'ZA-SECRET-BILLING'] as $excluded) {
            $this->assertStringNotContainsString($excluded, $everything, 'business type, industry and the two countries never leave the card');
        }
    }

    public function test_the_name_falls_back_to_the_company_name_and_empty_fields_are_dropped(): void
    {
        $this->says([$this->company(self::COMPANY, 'Northwind', $this->profile(['trading_name' => '  ', 'vat_number' => '', 'description' => null, 'logo' => null]))]);

        $card = $this->card()->for($this->owner, $this->team);

        $this->assertSame('Northwind', $card['company_name']);
        $this->assertArrayNotHasKey('company_vat', $card);
        $this->assertArrayNotHasKey('company_description', $card);
        $this->assertFalse($card['has_logo']);
    }

    public function test_nothing_is_asked_with_connect_off_or_an_unlinked_account_or_team(): void
    {
        config(['dotconnect.enabled' => false]);
        $this->assertSame([], $this->card()->for($this->owner, $this->team));

        config(['dotconnect.enabled' => true]);
        $this->assertSame([], $this->card()->for(User::factory()->withPersonalTeam()->create(), $this->team));
        $this->assertSame([], $this->card()->for($this->owner, $this->owner->personalTeam()));

        $this->assertSame(0, $this->hub->hits['context'], 'none of these asked InfoDot anything');
    }

    public function test_a_company_that_may_not_use_docs_gives_an_empty_card(): void
    {
        $this->says([$this->company(self::COMPANY, 'Northwind', $this->profile(), allowed: false)]);

        $this->assertSame([], $this->card()->for($this->owner, $this->team));
    }

    public function test_infodot_unreachable_is_an_empty_card_and_read_says_so(): void
    {
        $this->hub->down = true;

        $this->assertNull($this->card()->read($this->owner, $this->team));
        $this->assertSame([], $this->card()->for($this->owner, $this->team));
    }

    public function test_another_companys_profile_is_never_used(): void
    {
        // The person is in two companies; the team here is linked to Northwind only.
        $this->says([
            $this->company(self::OTHER_COMPANY, 'Globex', $this->profile(['trading_name' => 'Globex Holdings', 'vat_number' => '4999999999'])),
            $this->company(self::COMPANY, 'Northwind', $this->profile()),
        ]);

        $card = $this->card()->for($this->owner, $this->team);
        $this->assertSame('Northwind Traders', $card['company_name']);
        $this->assertSame('4123456789', $card['company_vat']);

        // A team linked to a company InfoDot does not list for this person: nothing.
        $stranger = Team::factory()->create(['user_id' => $this->owner->id, 'personal_team' => false, 'infodot_team_uuid' => '66666666-6666-4666-8666-666666666666']);
        $this->assertSame([], $this->card()->for($this->owner, $stranger));

        // InfoDot lists the company, but the person is not a member of the team here: nothing.
        $outsider = User::factory()->withPersonalTeam()->create(['infodot_user_uuid' => self::PERSON.'x']);
        $this->hub->people[self::PERSON.'x'] = $this->hub->people[self::PERSON];
        $this->assertSame([], $this->card()->for($outsider, $this->team));
    }

    // ---- the logo --------------------------------------------------------------------------------

    public function test_the_logo_is_fetched_from_the_hub_and_checked_like_an_upload(): void
    {
        $png = $this->png();
        $this->logo = fn (Request $request) => Http::response($png, 200, ['Content-Type' => 'image/png']);

        $logo = $this->card()->logo($this->owner, $this->team);

        $this->assertSame(['bytes' => $png, 'extension' => 'png'], $logo);
        Http::assertSent(fn (Request $request) => $request->url() === FakeHub::URL.'/api/connect/v1/people/'.self::PERSON.'/companies/'.self::COMPANY.'/logo'
            && $request->hasHeader('Authorization'));
    }

    public function test_a_missing_wrong_or_oversized_logo_is_nothing(): void
    {
        // Not deployed yet, or no logo: FakeHub answers 404.
        $this->assertNull($this->card()->logo($this->owner, $this->team));

        $this->logo = fn () => Http::response('<svg xmlns="http://www.w3.org/2000/svg"></svg>', 200, ['Content-Type' => 'image/png']);
        $this->assertNull($this->card()->logo($this->owner, $this->team), 'the type is sniffed from the bytes, not trusted from the header');

        $this->logo = fn () => Http::response($this->png().str_repeat("\0", CompanyCard::LOGO_MAX_BYTES), 200, ['Content-Type' => 'image/png']);
        $this->assertNull($this->card()->logo($this->owner, $this->team), 'over 1 MB is refused');

        $this->logo = fn () => Http::response('', 500);
        $this->assertNull($this->card()->logo($this->owner, $this->team));
    }

    // ---- the brand kit ---------------------------------------------------------------------------

    public function test_the_brand_page_offers_only_the_fields_that_are_empty(): void
    {
        BrandKit::create(['team_id' => $this->team->id, 'name' => 'Northwind (Pty) Ltd', 'contact' => ['phone' => '021 000 0000']]);

        $page = Livewire::actingAs($this->owner)->test(BrandKitManager::class)
            ->assertSee('From your InfoDot business profile')
            ->assertSee('12 Long Street, Cape Town')
            ->assertSee('2019/123456/07');

        $offered = $page->instance()->fromInfoDot();
        $this->assertSame(['address', 'email', 'website', 'registration', 'vat'], array_keys($offered['values']));
        $this->assertSame('https://northwind.example', $offered['values']['website'], 'a website without a scheme is made one Save accepts');
        $this->assertTrue($offered['logo']);
        $this->assertArrayNotHasKey('name', $offered['values'], 'a saved name is never offered');
        $this->assertArrayNotHasKey('phone', $offered['values'], 'a filled phone is never offered');
    }

    public function test_use_these_details_fills_the_empty_fields_and_save_stores_the_logo(): void
    {
        $png = $this->png();
        $this->logo = fn () => Http::response($png, 200, ['Content-Type' => 'image/png']);

        Livewire::actingAs($this->owner)->test(BrandKitManager::class)
            ->set('phone', '021 000 0000')
            ->call('useInfoDotDetails')
            ->assertSet('name', 'Northwind Traders')
            ->assertSet('phone', '021 000 0000')
            ->assertSet('address', '12 Long Street, Cape Town')
            ->assertSet('vat', '4123456789')
            ->assertSet('logoFromInfoDot', true)
            ->assertSee('The logo from your InfoDot profile is in the preview.')
            ->call('save')
            ->assertHasNoErrors();

        $kit = BrandKit::sole();
        $this->assertSame('Northwind Traders', $kit->name);
        $this->assertSame('021 000 0000', $kit->contact['phone'], 'a value the person typed is never overwritten');
        $this->assertSame('2019/123456/07', $kit->contact['registration']);
        $this->assertSame('4123456789', $kit->contact['vat']);
        $this->assertStringStartsWith('brand/'.$this->team->id.'/logo-', (string) $kit->logo_path);
        $this->assertStringEndsWith('.png', (string) $kit->logo_path);
        Storage::disk('local')->assertExists((string) $kit->logo_path);

        $audit = AuditLog::where('action', 'brand.updated')->sole();
        $this->assertEqualsCanonicalizing(['name', 'address', 'email', 'website', 'registration', 'vat', 'logo'], $audit->context['from_infodot']);
        $this->assertStringNotContainsString('Long Street', (string) json_encode($audit->context), 'the audit names fields, never values');
    }

    public function test_the_letterhead_contact_line_carries_the_registration_and_vat_numbers(): void
    {
        $kit = BrandKit::create(['team_id' => $this->team->id, 'name' => 'Northwind', 'contact' => ['phone' => '021 555 0101', 'registration' => '2019/123456/07', 'vat' => '4123456789']]);

        $this->assertSame('021 555 0101 · Reg. no. 2019/123456/07 · VAT no. 4123456789', Brand::contactLine($kit));
    }

    public function test_nothing_is_filled_before_the_person_presses_the_button(): void
    {
        Livewire::actingAs($this->owner)->test(BrandKitManager::class)
            ->assertSet('address', '')
            ->assertSet('vat', '')
            ->call('save');

        $this->assertArrayNotHasKey('address', BrandKit::sole()->contact ?? []);
        $this->assertNull(BrandKit::sole()->logo_path);
    }

    public function test_a_logo_that_cannot_be_fetched_does_not_stop_the_fill(): void
    {
        Livewire::actingAs($this->owner)->test(BrandKitManager::class)
            ->call('useInfoDotDetails')
            ->assertSet('logo', null)
            ->assertSee('The logo could not be fetched, so upload it here instead.')
            ->call('save')
            ->assertHasNoErrors();

        $this->assertNull(BrandKit::sole()->logo_path);
        $this->assertSame('12 Long Street, Cape Town', BrandKit::sole()->contact['address']);
    }

    public function test_a_fetched_logo_waits_in_temporary_upload_storage_and_never_reaches_the_brand_folder_unsaved(): void
    {
        $this->logo = fn () => Http::response($this->png(), 200, ['Content-Type' => 'image/png']);

        $page = Livewire::actingAs($this->owner)->test(BrandKitManager::class)->call('useInfoDotDetails');

        $pending = $page->get('logo');
        $this->assertInstanceOf(TemporaryUploadedFile::class, $pending);
        $this->assertStringStartsWith(FileUploadConfiguration::directory().'/', FileUploadConfiguration::path($pending->getFilename(), false));
        $this->assertTrue(FileUploadConfiguration::storage()->exists(FileUploadConfiguration::path($pending->getFilename(), false)));
        $this->assertSame([], Storage::disk('local')->allFiles('brand'), 'nothing is written to the brand folder before Save');

        // Never saved: Livewire's own sweep removes temporary uploads older than a day, this one included.
        $this->travel(25)->hours();
        Livewire::actingAs($this->owner)->test(BrandKitManager::class)
            ->set('logo', UploadedFile::fake()->image('other.png', 20, 20));
        $this->assertFalse(FileUploadConfiguration::storage()->exists(FileUploadConfiguration::path($pending->getFilename(), false)));
        $this->assertSame([], Storage::disk('local')->allFiles('brand'));
    }

    public function test_an_own_upload_replaces_the_infodot_logo(): void
    {
        $this->logo = fn () => Http::response($this->png(), 200, ['Content-Type' => 'image/png']);

        Livewire::actingAs($this->owner)->test(BrandKitManager::class)
            ->call('useInfoDotDetails')
            ->set('logo', UploadedFile::fake()->image('own.png', 80, 20))
            ->assertSet('logoFromInfoDot', false)
            ->call('save')
            ->assertHasNoErrors();

        $this->assertCount(1, Storage::disk('local')->allFiles('brand/'.$this->team->id));
        $this->assertNotContains('logo', AuditLog::where('action', 'brand.updated')->sole()->context['from_infodot']);
    }

    public function test_a_member_is_never_shown_the_profile_and_cannot_fill(): void
    {
        $member = User::factory()->withPersonalTeam()->create(['infodot_user_uuid' => '77777777-7777-4777-8777-777777777777']);
        $this->hub->people['77777777-7777-4777-8777-777777777777'] = $this->hub->people[self::PERSON];
        $this->team->users()->attach($member, ['role' => 'editor']);
        $member->forceFill(['current_team_id' => $this->team->id])->save();

        $page = Livewire::actingAs($member)->test(BrandKitManager::class)->assertDontSee('From your InfoDot business profile');
        $this->assertSame([], $page->instance()->fromInfoDot()['values']);
        $page->call('useInfoDotDetails')->assertForbidden();
    }

    public function test_infodot_unreachable_shows_one_calm_line(): void
    {
        $this->hub->down = true;

        Livewire::actingAs($this->owner)->test(BrandKitManager::class)
            ->assertSee('InfoDot could not be reached just now')
            ->assertDontSee('Use these details');
    }

    // ---- template variables ----------------------------------------------------------------------

    private function template(string $key): DocumentTemplate
    {
        return DocumentTemplate::where('template_key', $key)->sole();
    }

    public function test_the_gallery_fills_the_variables_the_template_uses(): void
    {
        $proposal = $this->template('sales-proposal');

        Livewire::actingAs($this->owner)->test(TemplateGallery::class)
            ->set('show', true)
            ->assertSee('Fill in my business details from InfoDot')
            ->assertSee('Northwind Traders')
            ->call('useTemplate', $proposal->id)
            ->assertRedirect();

        $doc = Document::latest('id')->firstOrFail();
        $this->assertSame([
            'company_name' => 'Northwind Traders',
            'company_address' => '12 Long Street, Cape Town',
            'company_phone' => '021 555 0101',
            'company_email' => 'hello@northwind.example',
            'company_website' => 'northwind.example',
            'company_vat' => '4123456789',
        ], $doc->variables, 'only the company details the proposal uses (no description, no registration)');
        $this->assertStringContainsString('Northwind Traders', (string) $doc->content);
        $this->assertStringContainsString('{{client_name}}', (string) $doc->content, 'anything else stays a visible placeholder');
    }

    public function test_a_rewritten_general_template_fills_the_business_name_like_the_library_does(): void
    {
        $this->seed(DocumentTemplateSeeder::class);

        Livewire::actingAs($this->owner)->test(TemplateGallery::class)
            ->call('useTemplate', $this->template('meeting-notes')->id)
            ->assertRedirect();

        $doc = Document::latest('id')->firstOrFail();
        $this->assertSame(['company_name' => 'Northwind Traders'], $doc->variables, 'meeting notes use only the business name from InfoDot');
        $this->assertStringContainsString('Northwind Traders', (string) $doc->content);
        $this->assertStringContainsString('{{meeting_name}}', (string) $doc->content, 'the meeting details stay visible placeholders');
    }

    public function test_the_filled_details_reach_print_and_word(): void
    {
        Livewire::actingAs($this->owner)->test(TemplateGallery::class)->call('useTemplate', $this->template('company-profile')->id);
        $doc = Document::latest('id')->firstOrFail();

        $this->assertStringContainsString('2019/123456/07', app(PrintRenderer::class)->html($doc));

        $path = (new DocxExporter)->export($doc->content_json, $doc, app(StyleEngine::class)->resolve($doc));
        $zip = new \ZipArchive;
        $zip->open($path);
        $xml = (string) $zip->getFromName('word/document.xml');
        $zip->close();
        $this->assertStringContainsString('Northwind Traders', $xml);
        $this->assertStringContainsString('4123456789', $xml);
    }

    public function test_unticked_nothing_is_filled(): void
    {
        Livewire::actingAs($this->owner)->test(TemplateGallery::class)
            ->set('fillCompanyDetails', false)
            ->call('useTemplate', $this->template('sales-proposal')->id);

        $doc = Document::latest('id')->firstOrFail();
        $this->assertEmpty($doc->variables);
        $this->assertStringContainsString('{{company_name}}', (string) $doc->content);
    }

    public function test_brand_kit_values_win_and_missing_values_stay_placeholders(): void
    {
        BrandKit::create(['team_id' => $this->team->id, 'name' => 'Northwind Brand Name', 'contact' => ['email' => 'brand@northwind.example']]);
        $this->says([$this->company(self::COMPANY, 'Northwind', $this->profile(['vat_number' => '', 'registration_number' => '']))]);

        Livewire::actingAs($this->owner)->test(TemplateGallery::class)->call('useTemplate', $this->template('company-profile')->id);

        $doc = Document::latest('id')->firstOrFail();
        $this->assertSame('Northwind Brand Name', $doc->variables['company_name']);
        $this->assertSame('brand@northwind.example', $doc->variables['company_email']);
        $this->assertSame('12 Long Street, Cape Town', $doc->variables['company_address'], 'InfoDot fills what the kit does not say');
        $this->assertArrayNotHasKey('company_vat', $doc->variables);
        $this->assertStringContainsString('{{company_vat}}', (string) $doc->content);
    }

    public function test_infodot_unreachable_still_creates_the_document(): void
    {
        $this->hub->down = true;

        Livewire::actingAs($this->owner)->test(TemplateGallery::class)
            ->set('show', true)
            ->assertSee('InfoDot could not be reached')
            ->call('useTemplate', $this->template('sales-proposal')->id)
            ->assertRedirect();

        $this->assertEmpty(Document::latest('id')->firstOrFail()->variables);
    }

    public function test_the_new_document_sheet_shows_and_fills_the_company_of_the_chosen_folder(): void
    {
        $root = app(FilesService::class)->root($this->team);

        Livewire::actingAs($this->owner)->test(Index::class)
            ->call('openSmartSave')
            ->set('newDocumentName', 'Letter to the landlord')
            ->set('newDocumentFolderId', $root->id)
            ->set('newDocumentTemplateId', $this->template('business-letter')->id)
            ->assertSee('Fill in my business details from InfoDot')
            ->assertSee('Northwind Traders')
            ->assertDontSee('2019/123456/07', false)
            ->call('createDocumentAtLocation')
            ->assertRedirect();

        $this->assertSame(['company_name' => 'Northwind Traders'], Document::where('title', 'Letter to the landlord')->sole()->variables);

        // Filed in the personal workspace, which no InfoDot company backs: nothing is filled.
        Livewire::actingAs($this->owner)->test(Index::class)
            ->call('openSmartSave')
            ->set('newDocumentName', 'Private letter')
            ->set('newDocumentFolderId', app(FilesService::class)->root($this->owner->personalTeam())->id)
            ->set('newDocumentTemplateId', $this->template('business-letter')->id)
            ->call('createDocumentAtLocation');

        $this->assertEmpty(Document::where('title', 'Private letter')->sole()->variables);
    }

    public function test_the_sheet_fills_nothing_when_unticked(): void
    {
        Livewire::actingAs($this->owner)->test(Index::class)
            ->call('openSmartSave')
            ->set('newDocumentName', 'Terms')
            ->set('newDocumentFolderId', app(FilesService::class)->root($this->team)->id)
            ->set('newDocumentTemplateId', $this->template('customer-terms-and-conditions')->id)
            ->assertSee('A starting point, not legal advice.')
            ->assertSee('Written for South Africa.')
            ->set('fillCompanyDetails', false)
            ->call('createDocumentAtLocation');

        $this->assertEmpty(Document::where('title', 'Terms')->sole()->variables);
    }

    public function test_a_process_step_leaves_the_company_details_as_placeholders(): void
    {
        $pass = $this->hub->pass(['aud' => 'docs', 'sub' => self::PERSON, 'use' => 'on_behalf', 'company' => self::COMPANY, 'role' => 'owner', 'scope' => 'work.create']);

        $this->withToken($pass)->postJson('/api/connect/v1/work', [
            'source' => 'infodot:process-step:'.Str::uuid(),
            'kind' => 'company-profile',
            'title' => 'Our company profile',
        ])->assertCreated();

        // Nobody sees the values on this path, so nothing is filled (owner's rule; Dot.Sheet does the same).
        $doc = Document::where('title', 'Our company profile')->sole();
        $this->assertEmpty($doc->variables);
        $this->assertStringContainsString('{{company_name}}', (string) $doc->content);
        $this->assertStringNotContainsString('Northwind Traders', (string) $doc->content);
    }

    public function test_fill_never_overwrites_a_value(): void
    {
        $this->assertSame(
            ['company_name' => 'Chosen', 'company_vat' => '4123', 'other' => 'x'],
            CompanyVariables::fill(['company_name' => 'Chosen', 'company_vat' => ' ', 'other' => 'x'], ['company_name' => 'InfoDot', 'company_vat' => '4123', 'industry' => 'Mining']),
        );
    }
}

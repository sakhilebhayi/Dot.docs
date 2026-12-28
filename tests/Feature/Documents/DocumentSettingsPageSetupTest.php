<?php

namespace Tests\Feature\Documents;

use App\Documents\DocumentStore;
use App\Livewire\Documents\DocumentSettings;
use App\Models\User;
use Database\Seeders\DocumentStyleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class DocumentSettingsPageSetupTest extends TestCase
{
    use RefreshDatabase;

    public function test_valid_page_setup_is_saved_onto_the_document(): void
    {
        $this->seed(DocumentStyleSeeder::class);
        $user = User::factory()->create();
        $doc = app(DocumentStore::class)->create($user, 'Monthly report');
        $originalVersion = $doc->version;

        Livewire::actingAs($user)
            ->test(DocumentSettings::class, ['uuid' => $doc->uuid])
            ->set('pageSize', 'Letter')
            ->set('orientation', 'landscape')
            ->set('marginTop', '30mm')
            ->set('marginRight', '15mm')
            ->set('marginBottom', '30mm')
            ->set('marginLeft', '15mm')
            ->set('header', '{{ title }}')
            ->set('footer', 'Draft - page {{ page }}')
            ->call('savePageSetup')
            ->assertHasNoErrors();

        // The header equals the style's own, so it is not stored (R2-3c: saving the margins must not freeze the
        // style's or the brand's band into the document); the footer was changed, so it is.
        $doc->refresh();
        $this->assertSame([
            'size' => 'Letter',
            'orientation' => 'landscape',
            'margins' => ['top' => '30mm', 'right' => '15mm', 'bottom' => '30mm', 'left' => '15mm'],
            'footer' => 'Draft - page {{ page }}',
        ], $doc->page_setup);

        // Page setup is not document content: saving it must never bump
        // documents.version or cut a version snapshot (see .ai/rules/print.md).
        $this->assertSame($originalVersion, $doc->version);
        $this->assertDatabaseCount('document_versions', 0);
    }

    public function test_invalid_orientation_is_rejected(): void
    {
        $this->seed(DocumentStyleSeeder::class);
        $user = User::factory()->create();
        $doc = app(DocumentStore::class)->create($user, 'Monthly report');

        Livewire::actingAs($user)
            ->test(DocumentSettings::class, ['uuid' => $doc->uuid])
            ->set('orientation', 'sideways')
            ->call('savePageSetup')
            ->assertHasErrors(['orientation']);

        $doc->refresh();
        $this->assertNull($doc->page_setup);
    }

    public function test_the_header_and_footer_position_is_saved_and_checked(): void
    {
        $this->seed(DocumentStyleSeeder::class);
        $user = User::factory()->create();
        $doc = app(DocumentStore::class)->create($user, 'Monthly report');

        Livewire::actingAs($user)
            ->test(DocumentSettings::class, ['uuid' => $doc->uuid])
            ->assertSet('footerAlign', 'left')
            ->set('footerAlign', 'right')
            ->call('savePageSetup')
            ->assertHasNoErrors()
            ->set('headerAlign', 'justify')
            ->call('savePageSetup')
            ->assertHasErrors(['headerAlign']);

        // Only what differs from the default is stored.
        $this->assertSame('right', $doc->refresh()->page_setup['footerAlign']);
        $this->assertArrayNotHasKey('headerAlign', $doc->page_setup);

        Livewire::actingAs($user)
            ->test(DocumentSettings::class, ['uuid' => $doc->uuid])
            ->assertSet('footerAlign', 'right');
    }
}

<?php

use App\Documents\DocumentMedia;
use App\Http\Controllers\AccessRequestController;
use App\Http\Controllers\Auth\EcosystemAuthController;
use App\Http\Controllers\BrandLogoController;
use App\Http\Controllers\CommentEmailPreferenceController;
use App\Http\Controllers\CspReportController;
use App\Http\Controllers\DocumentAutosaveController;
use App\Http\Controllers\DocumentExportController;
use App\Http\Controllers\DocumentImageController;
use App\Http\Controllers\DocumentImportController;
use App\Http\Controllers\DocumentOpenController;
use App\Http\Controllers\DocumentSyncController;
use App\Http\Controllers\DocumentSyncMetricsController;
use App\Http\Controllers\FileUploadController;
use App\Http\Controllers\FileViewController;
use App\Http\Controllers\GuardianHealthController;
use App\Http\Controllers\LandingController;
use App\Http\Controllers\MediaController;
use App\Http\Controllers\PublishedDocumentController;
use App\Http\Controllers\SchedulerProbeController;
use App\Http\Controllers\TemplatePreviewController;
use App\Http\Middleware\AuthenticateGuardian;
use App\Http\Middleware\EnsureCompanyEntitled;
use App\Http\Middleware\QuietSession;
use App\Livewire\Company\BrandKitManager;
use App\Livewire\Documents\Bin;
use App\Livewire\Documents\DocumentSettings;
use App\Livewire\Documents\Editor;
use App\Livewire\Documents\Index;
use App\Livewire\Documents\ShareManager;
use App\Livewire\Documents\SlashCommandManager;
use App\Livewire\Documents\VersionHistory;
use App\Livewire\Files\Navigator;
use App\Models\Document;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Http\Request;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Illuminate\View\Middleware\ShareErrorsFromSession;
use Laravel\Fortify\Features;
use Laravel\Jetstream\Jetstream;

Route::post('/auth/ecosystem', [EcosystemAuthController::class, 'handle'])
    ->withoutMiddleware(['Illuminate\Foundation\Http\Middleware\PreventRequestForgery', 'Illuminate\Foundation\Http\Middleware\VerifyCsrfToken', 'Illuminate\Foundation\Http\Middleware\ValidateCsrfToken'])->name('auth.ecosystem');

// Browsers POST Content-Security-Policy violation reports here (the policy is enforced, see SecurityHeaders). The browser sends
// no cookie, CSRF token or login, so the route drops the web group's session and CSRF middleware: a report neither starts a
// session nor needs one. Throttled per IP; the controller keeps only the violated directive and the blocked host.
Route::post('/csp-report', CspReportController::class)
    ->withoutMiddleware([StartSession::class, ShareErrorsFromSession::class, PreventRequestForgery::class])
    ->middleware('throttle:60,1,csp-report')
    ->name('csp.report');

// The comment-email switch behind the link in every comment email (EA-3 / E-06). The signature is the credential, so
// it works signed out and from a mail client's one-click POST, which carries no CSRF token.
Route::get('/email/comments/{user}', [CommentEmailPreferenceController::class, 'show'])
    ->middleware(['signed', 'throttle:30,1,email-prefs'])
    ->name('email.comments');
Route::post('/email/comments/{user}', [CommentEmailPreferenceController::class, 'update'])
    ->middleware(['signed', 'throttle:30,1,email-prefs'])
    ->withoutMiddleware([PreventRequestForgery::class])
    ->name('email.comments.update');

// Links minted before the token moved into a POST body carried it in the URL. They are no longer honoured:
// the visitor is sent to the normal sign-in page and the token in the URL is never read.
Route::get('/auth/ecosystem', [EcosystemAuthController::class, 'legacy']);

// Public liveness probe (no auth, no secrets): answers 503 once the cron
// scheduler or the queue worker has not been heard from. Watched from GitHub by
// .github/workflows/scheduler-watchdog.yml.
Route::get('/up/scheduler', SchedulerProbeController::class)->name('up.scheduler');

// Guardian observability report for Dot.Brain (dot-guardian/v1): operational
// internals, so bearer-authenticated with a dedicated token (503 when none is
// configured) rather than public like /up and /up/scheduler.
Route::get('/guardian/health', GuardianHealthController::class)
    ->middleware(AuthenticateGuardian::class)
    ->name('guardian.health');

Route::get('/', function () {
    return view('welcome');
});

// Cookie Policy — Jetstream's termsAndPrivacyPolicy feature covers terms.show/policy.show
// natively (registered at /terms-of-service and /privacy-policy, reading resources/markdown/
// terms.md and policy.md). There's no Jetstream equivalent for a Cookie Policy, so this one is
// wired by hand, following the exact same Markdown-source convention.
Route::get('/cookies', function () {
    return view('cookies', [
        'cookies' => Str::markdown(file_get_contents(Jetstream::localizedMarkdownPath('cookies.md'))),
    ]);
})->name('cookies');

// Deploy-triggered LSCache purge. Visiting this URL makes LiteSpeed's LSCache
// module (server-level, cPanel-side — see .ai/rules for why this app can
// never be served from cache) see the X-LiteSpeed-Purge response header and
// purge every cached page; the client never sees that header, LiteSpeed
// strips it. `signed` proves the link was minted on this server with
// APP_KEY, the same way `files.view` does, so nothing outside the deploy
// pipeline can trigger a purge. See PurgeLiteSpeedCache (`cache:purge-
// litespeed`), which mints this URL, and .github/workflows/deploy.yml,
// which requests it as the last step of every deploy.
Route::get('/ops/purge-cache', function () {
    return response()->noContent()->header('X-LiteSpeed-Purge', '*');
})->middleware('signed')->name('ops.purge-cache');

// Pictures inside documents, to whoever may read the document - signed in, or through its live public link
// (R2-1 / S-13; App\Documents\DocumentMedia). Outside the signed-in group on purpose: published pages show them too.
Route::get('/media/{uuid}/{file}', MediaController::class)
    ->where(['uuid' => '[0-9a-fA-F-]{36}', 'file' => DocumentMedia::FILE])
    ->name('documents.media');

// Public shared document view (with optional password & expiry enforcement)

Route::get('/shared/{uuid}', function (string $uuid) {
    $document = Document::where('uuid', $uuid)
        ->where('is_public', true)
        ->firstOrFail();

    // Check expiry
    if ($document->share_expires_at && $document->share_expires_at->isPast()) {
        abort(410, 'This share link has expired.');
    }

    // Check password
    if ($document->share_password) {
        return view('documents.shared-password', compact('document'));
    }

    $document->recordView();

    return view('documents.shared', compact('document'));
})->name('documents.shared');

Route::post('/shared/{uuid}', function (string $uuid, Request $request) {
    $document = Document::where('uuid', $uuid)
        ->where('is_public', true)
        ->firstOrFail();

    if ($document->share_expires_at && $document->share_expires_at->isPast()) {
        abort(410, 'This share link has expired.');
    }

    $request->validate(['password' => 'required|string']);

    if (! Hash::check($request->password, $document->share_password)) {
        return back()->withErrors(['password' => 'Incorrect password.']);
    }

    // The page's pictures are fetched separately (/media/...): they need to know this visitor unlocked it.
    $request->session()->put(DocumentMedia::unlockKey($document->uuid), DocumentMedia::unlockStamp($document));

    $document->recordView();

    return view('documents.shared', compact('document'));
})->middleware('throttle:published-unlock')->name('documents.shared.unlock');

// The published page. Same access rules as /shared/{uuid} above, on a name
// the writer chose - see App\Http\Controllers\PublishedDocumentController.
Route::get('/d/{slug}', [PublishedDocumentController::class, 'show'])
    ->where('slug', '[a-z0-9-]+')
    ->name('documents.published');

Route::post('/d/{slug}', [PublishedDocumentController::class, 'unlock'])
    ->where('slug', '[a-z0-9-]+')
    ->middleware('throttle:published-unlock')
    ->name('documents.published.unlock');

Route::middleware([
    'auth:sanctum',
    config('jetstream.auth_session'),
    'verified',
    // R-50: the company must still hold Dot.docs. Published and shared pages above are deliberately outside.
    EnsureCompanyEntitled::class,
])->group(function () {
    // Where a person arrives from InfoDot. One company at a time: see LandingController.
    Route::get('/dashboard', LandingController::class)->name('dashboard');

    // Documents
    Route::get('/documents', Index::class)->name('documents.index');
    Route::get('/documents/bin', Bin::class)->name('documents.bin');
    // The company's brand kit (R2-3c): seen by its members, changed by its owner and admins.
    Route::get('/brand', BrandKitManager::class)->name('brand.index');
    Route::get('/brand/logo', BrandLogoController::class)->name('brand.logo');
    Route::get('/documents/{uuid}/edit', Editor::class)->name('documents.edit');
    // The destination of an InfoDot deep link: a document, by uuid. Re-authorised by the policy.
    Route::get('/o/{uuid}', DocumentOpenController::class)->name('documents.open');
    // R2-3b: ask the owner for access to a document a link opened but this person cannot read.
    Route::post('/o/{uuid}/request-access', [AccessRequestController::class, 'store'])->name('documents.request-access');
    Route::get('/documents/{uuid}/settings', DocumentSettings::class)->name('documents.settings');
    Route::get('/documents/{uuid}/share', ShareManager::class)->name('documents.share');
    Route::get('/documents/{uuid}/history', VersionHistory::class)->name('documents.history');
    // T5: a template drawn as a document for the gallery's preview frame. Found through visibleTo(); nothing is saved.
    Route::get('/templates/{template}/preview', TemplatePreviewController::class)->whereNumber('template')->name('templates.preview');

    // Slash commands (user-level, not per-document)
    Route::get('/settings/slash-commands', SlashCommandManager::class)->name('slash-commands.index');

    // Image uploads inside documents
    Route::post('/documents/{uuid}/images', [DocumentImageController::class, 'store'])
        ->name('documents.images.store');

    // Last-chance autosave. The editor flushes its pending document here with
    // navigator.sendBeacon() on pagehide, where a Livewire request cannot be
    // issued at all (CommitBus defers on a 5 ms timer the unloading page never
    // runs). See App\Http\Controllers\DocumentAutosaveController.
    Route::post('/documents/{uuid}/autosave', [DocumentAutosaveController::class, 'store'])
        ->name('documents.autosave');

    // What an open editor polls to stay in step: the current version, who
    // is here, and the document itself when the caller's copy is behind.
    // No throttle middleware: it is called every second or two by design.
    // See App\Http\Controllers\DocumentSyncController.
    // QuietSession: a poll that changes nothing in the session does not write it back (see
    // App\Http\Middleware\StartSession) - one session-row write per poll, inside SQLite's write lock, otherwise.
    Route::post('/documents/{uuid}/sync', [DocumentSyncController::class, 'store'])
        ->middleware(QuietSession::class)
        ->name('documents.sync');

    // The counters of the sync layer (merges, losses, failed saves, who was
    // here), flushed by the editor page once a minute and by beacon on
    // leaving. Counts and kinds only; throttled; any `view` may send. See
    // App\Http\Controllers\DocumentSyncMetricsController.
    Route::post('/documents/{uuid}/sync-metrics', DocumentSyncMetricsController::class)
        ->middleware('throttle:sync-metrics')
        ->name('documents.sync-metrics');

    // Export
    Route::get('/documents/{uuid}/export/{format}', [DocumentExportController::class, 'export'])
        ->where('format', 'pdf|word|html|markdown')
        ->name('documents.export');

    // Print Preview mode's <iframe> - the same PDF, inline disposition and
    // its own rate-limit budget, never the download route (see
    // DocumentExportController::previewPdf() and .ai/rules/documents-io.md).
    Route::get('/documents/{uuid}/preview.pdf', [DocumentExportController::class, 'previewPdf'])
        ->name('documents.preview-pdf');

    // The same export, filed in the shared tree instead of downloaded.
    Route::post('/documents/{uuid}/export/{format}/save-to-files', [DocumentExportController::class, 'saveToFiles'])
        ->where('format', 'pdf|word|html|markdown')
        ->name('documents.export.save-to-files');

    // The shared Dot.Files tree
    Route::get('/files', Navigator::class)->name('files.index');

    Route::post('/files/{parent}/upload', [FileUploadController::class, 'store'])
        ->name('files.upload');
    // Files > Import a document: a new document in that folder, filled from the file (R2-3 / F-05).
    Route::post('/files/{parent}/import', [DocumentImportController::class, 'intoFolder'])
        ->name('files.import');

    // Import
    Route::post('/documents/{uuid}/import', [DocumentImportController::class, 'store'])
        ->name('documents.import');

    // Reading one file out of the private `files` disk. `signed` proves the
    // link was minted here and has not expired (10 minutes); the controller
    // then checks the viewer belongs to the FILE'S team, so a signed link
    // is not a bearer token for anyone who happens to be logged in.
    Route::get('/files/{file}/view', [FileViewController::class, 'show'])
        ->middleware('signed')
        ->name('files.view');
});

// Public sign-up is closed (accounts are created by InfoDot at first sign-in). Keep the named route so any link or
// invitation email that points at it lands on the login page instead of failing.
if (! Features::enabled(Features::registration())) {
    Route::redirect('/register', '/login')->name('register');
}

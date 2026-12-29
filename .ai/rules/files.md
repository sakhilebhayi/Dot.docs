---
paths:
  - 'app/Files/**'
  - 'app/Models/Files/**'
  - 'app/Console/Commands/AdoptFilesTree.php'
  - 'app/Policies/ObjPolicy.php'
  - 'app/Livewire/Files/**'
  - 'app/Http/Controllers/FileUploadController.php'
  - 'app/Http/Controllers/FileViewController.php'
  - 'app/Actions/Jetstream/DeleteUser.php'
---

# Files

## The shared Dot.Files tree is ONE table set, and the migration order is what makes it land

`objects` is the tree (one row per node), `files` and `folders` are the two blob/label types Dot.Files owns, and Dot.Doc reads and writes the same three tables — there is no sync layer and no Dot.Doc folder table any more. `objects.objectable_type` holds a MORPH-MAP ALIAS (`file` / `folder` / `document`, registered in `AppServiceProvider::boot()`), never a class name, so neither product's namespaces leak into rows the other one reads. Every table is created behind `Schema::hasTable()` (the Dot.Brain ADR-0013 convention this repo already uses for `users`/`teams`): whichever app migrates first against the shared database creates them, the rest skip.

`folders` is the collision point, and the ONLY ordering that survives `php artisan migrate` from an empty database AND from one already carrying Dot.Doc's legacy folder system is:

1. `2026_09_08_000001` creates `objects`, `files` and the folder table under the NON-COLLIDING name `tree_folders`; Dot.Doc's legacy `folders` (owner_id/team_id/parent_id/name, no uuid) is left completely alone.
2. `2026_09_08_000002` renames the legacy table aside to `document_folders_legacy`, then renames `tree_folders` → `folders`.
3. `2026_09_08_000003` runs `dot:files:adopt-tree`, then drops `documents.folder_id` and `document_folders_legacy` — the column before the table, because the foreign key followed the rename.
4. `2026_09_08_000004` adds the two uniqueness constraints the tree needs from the database (see below).

Dot.Doc's OWN pre-2026_09_08 folder migrations are part of that sequence too, because they run chronologically FIRST: `2026_08_10_161301_create_folders_table` skips creating anything when a `folders` already exists (a re-run, or the shared table a Dot.Files instance made), and `2026_08_10_161302` skips adding `documents.folder_id` when `folders` is the shared shape. Unguarded, 161301 crashed `php artisan migrate` mid-batch with "table folders already exists" against exactly the shared-database scenario the rest of this set exists to support — `tests/Feature/Files/SharedTreeMigrateTest` runs the real command against a throwaway database to keep that honest.

The rename comes BEFORE adoption, not after. `App\Models\Files\Folder` names exactly one table (`folders`, pinned with `protected $table`), and adoption writes through that model and through `FilesService`, so there has to be a `folders` for it to reach by the time it runs. The first WIP created the shared table straight over the name in 000001 and shipped nine `QueryException`s — "table folders has no column named owner_id" — because the legacy `Folder` model was still inserting into it. Tell the two apart by SHAPE, never by name: a `folders` WITH a `uuid` column is the shared one, WITHOUT is Dot.Doc's legacy table.

`dot:files:adopt-tree` owns NO schema. It refuses to run unless `objects` exists and `folders` has a `uuid` column, precisely so a run before 000002 cannot write shared rows into the legacy table. `--dry-run` therefore writes nothing at all — not a row, not a table.

## FilesService never trusts `currentTeam`

Every method takes its team from the object it was handed — `$parent->team_id`, or the `Team` argument on `root()` — and never from `Auth::user()->currentTeam`. Dot.Files' own `HasTeamScope` reads `currentTeam` and falls OPEN when a user has none, which is how a team-less session could see another team's rows; nothing in `App\Files\FilesService` consults the session at all, so that failure mode is unreachable from this side. There is deliberately NO global team scope on `App\Models\Files\Obj` either — adding one would reintroduce exactly the bug the service closes.

The ACTOR is a separate argument from the team, and every mutating method authorises through `ObjPolicy` (`Gate::forUser($actor)`), so a caller that forgets to authorise cannot open a hole. `ObjPolicy` answers off the node's OWN `team_id`, so switching current team never widens or narrows what a person can reach. `create` is authorised against the PARENT (`Gate::authorize('create', [Obj::class, $parent])`).

The one place `currentTeam` is read is picking WHICH workspace to open when nothing was named — `BrowsesTheTree::workspaceTeam()` (shared by `Documents\Index` and `Files\Navigator`), `DocumentStore::create()`'s fallback. Everything after that derives from a node, which is what keeps an id or uuid in a query string from reaching another team's rows.

## `deleteObject` means three different things, and that is the point

- a **document** node is soft-deleted (the document keeps its own trash/restore lifecycle) and its `objects` row goes, so it leaves the browser at once. `DocumentObserver::restored()` files it again at the team root, because a restore would otherwise bring back a document nothing lists.
- a **folder** with anything in it is REFUSED with a `ValidationException` — cascading would take real documents and files down with a piece of filing. Dot.Doc's old folder table nulled `documents.folder_id` on delete, which silently rearranged someone's filing; the shared tree does not get to do that.
- a **file** takes its blob off the `files` disk with it, since nothing else references it.

The team root (`parent_id === null`) can be neither moved nor deleted.

## Blobs live on a private disk reached only through a signed route

The `files` disk is `local`, rooted at `FILES_ROOT` (default `storage/app/files`), `visibility => private`, and is NOT exposed under `public/storage`. Both products point it at ONE directory so a `files.path` row written by either resolves to the same bytes. `FilesService::createFile()` composes the stored path itself — `documents/{team_id}/{40 random chars}.{sanitised extension}` — so nothing a person can type decides where bytes land; only the extension survives.

`FileViewController` is the only way back out, and it needs BOTH gates: the `signed` middleware (10-minute expiry) proves the link was minted here, and the controller then checks the viewer belongs to the FILE's team — a signed link is not a bearer token for anyone who happens to be logged in. The path is resolved with the same `realpath()`-containment discipline `DocumentMedia::exportPath()` uses (`.ai/rules/documents-io.md`): a row on a SHARED database was not necessarily written by this app, so what it resolves to is proved to be under the disk root before anything is read.

## Move is a sheet, not a drag

There is no drag-and-drop anywhere in the tree UI and no `resources/js/files/tree.js`. Opening a folder is navigation (a button that changes which folder is listed, with breadcrumbs back up), and Move is a `.sheet` folder picker built from `FilesService::folderChoices($teamId)` — the same APG pattern `documents/index.blade.php` established for rename, Escape closing it and returning focus to the control that opened it. That is keyboard-operable from the first commit rather than as a fallback bolted onto a pointer gesture, and it is why there is no custom JS file to keep in step with the Livewire state.

## Nothing uploaded is ever rendered in this origin unless it is on the inline allow-list
FilesService::createFile() stores bytes VERBATIM (no re-encoding, unlike DocumentImageController's raster WebP pass) and FileViewController serves them back, so the type decides whether a file can run as a document with the viewer's session. Two halves, both required: FileUploadController's mimetypes: list excludes image/svg+xml entirely (an SVG is a script that renders as a picture; it is not a documented Files use case), and FileViewController sends Content-Disposition: inline ONLY for its INLINE_TYPES allow-list (png/jpeg/gif/webp, pdf, text/plain|markdown|csv) and `attachment` for everything else. The second half is not redundant: `files` is a SHARED table, so a row written by a Dot.Files instance can name any type at all. Do not widen either list to text/html or image/svg+xml. Covered by NavigatorTest::test_an_svg_upload_is_refused and FileViewTest's two disposition cases.

## Deleting a document ALWAYS goes through FilesService::deleteObject
Never call $document->delete() from a UI path. The service soft-deletes the document AND drops its `objects` row in one transaction; a raw delete leaves the node behind, where it is invisible in every listing (children() rejects a node whose objectable is gone) yet still counts in deleteObject()'s "is anything filed in here" check - so the folder that held it can never be deleted again, with no user-facing recovery. DocumentSettings::delete() shipped with exactly that bug in Task 14 and now routes through the service. The same reasoning covers the one delete that CANNOT route through it: DeleteUser::forgetTreeNodes() removes the nodes by hand before documents.owner_id's FK cascade hard-deletes the documents themselves.

## root() and registerDocument() are races the DATABASE decides, not PHP
Both resolve a node with a query and create one if it was missing, which two concurrent first-time callers can both pass - two roots for one team, or two live nodes for one document, and neither is recoverable afterwards. Migration 2026_09_08_000004 adds the two constraints that settle it: objects(objectable_type, objectable_id) unique, and a PARTIAL unique index on objects(team_id) WHERE parent_id IS NULL AND objectable_type = 'folder' (pgsql and sqlite - identical syntax, and sqlite is what the suite runs on; on MariaDB, which has none, the invisible generated column objects.root_of_team carries the same rule). Both call sites catch UniqueConstraintViolationException and re-fetch the winner's row instead of raising, and both create inside DB::transaction so a nested call rolls back to a SAVEPOINT rather than poisoning a caller's transaction on postgres. Any new writer of `objects` follows the same shape. If the migration ever fails with "could not create unique index", the data already carries duplicates - merge them, do not drop the constraint.

## Deleting an account hands company documents over (EA-2, 2026-11-26)
The owner decided (enterprise audit S-03) and App\Actions\Jetstream\DeleteUser enforces: (1) a document in a team that stays passes to that team's owner in place (same team, folder and tree node; `document.owner_transferred` audit row), binned ones included; (2) every other document the leaver owns is soft-deleted, its tree node removed, and its owner becomes null when the account row goes; `doc:purge-deleted-accounts` (daily 03:15, after the backup) force-deletes documents that are BOTH trashed AND ownerless after 30 days - never an ordinary binned document of a living account; (3) an owner of a team that has other members cannot delete their account (ValidationException on `password`); (4) documents.owner_id, document_versions.created_by, comments.user_id and document_templates.created_by are nullOnDelete (migration 2026_11_26_000001), so history and comments stay and the pages say "Former member". A null `owner_id` therefore only ever appears on a trashed document awaiting purge: code that loads trashed documents must allow for it. Never restore one by hand: `doc:restore-deleted-account-document {uuid} {email}` restores AND gives it an owner in one step. Support moves team ownership with `doc:transfer-team-ownership {team} {email}` (no screen yet). Also on deletion: other people's documents in a team that goes with the leaver move to their owner's personal team root; the leaver's webhooks on handed-over documents pass to the new owner; their personal tags, AI suggestions and slash commands still cascade away (personal, not company data). Every purge writes a `document.purged` audit row.

## Every tree page shares BrowsesTheTree
App\Livewire\Documents\Index, App\Livewire\Files\Navigator and App\Livewire\Documents\LocationPicker (the smart-save sheet's location field) all stand in the tree, and the first two had their own copies of three small pieces: the currentTeam-then-personalTeam workspace lookup, the "resolve this folder id, fall back to my own root when it is missing, foreign or not a folder" rule, and guarded(), which turns a FilesService ValidationException into an error on the field that caused it. They live in App\Livewire\Files\BrowsesTheTree now. Put a new tree page on the trait rather than copying them again, and change the fallback rule in one place - it is a security-shaped rule (a foreign id must show YOUR root, never theirs, and never a 403 that confirms the folder exists).

The fallback is for an id that arrives from a BOOKMARK. An ACTION TARGET never goes through it: it is found, authorised through `ObjPolicy` and checked for being a folder, directly, the way `Files\Navigator::node()` does it. `Documents\Index::chosenLocation()` follows that rule exactly - there is NO special case here. Inferring a refusal by watching whether the fallback substituted (which is what it used to do) is both indirect and wrong: it cannot tell a folder in another team (403) from a folder DELETED while the sheet was open (404 with a message the writer can read, since their name and template are still in the sheet). `LocationPicker::resolve()` authorises its own answer through `ObjPolicy` as well - its `selectedId` is a public Livewire property and can be set without ever calling `selectFolder()`, so the method cannot lean on the component's happy path (`LocationPickerTest::test_resolve_refuses_a_folder_outside_the_users_team_on_its_own` pins that gate on its own).

**The two gates are separate, and `resolve()` has no production caller.** `Index::createDocumentAtLocation()` does not ask the embedded picker for the node: it re-derives it from its own `$newDocumentFolderId` through `chosenLocation()`, which runs the find + authorise + is-it-a-folder itself (the picker is a child component, and the parent must not take a child's word for an id it will file a document at). `resolve()` is the picker's own gate on the same question, covered by its own tests, and the sheet's markup is the only thing wired to the picker today. Phase 3 has to touch BOTH to make recents/favourites/starred reach document creation - extending `LocationPicker` alone changes what the sheet OFFERS and nothing about what `chosenLocation()` will accept.

A document's `team_id` is the LOCATION's team, never the session's `currentTeam`. `DocumentStore::create()` defaults it to `$owner->currentTeam`, while `FilesService::registerDocument()` stamps the tree node with `$parent->team_id`; a document filed into another of the writer's teams then has a node and a row that disagree, and team B lists a title in the Navigator (`children()` runs no `DocumentPolicy`) that nobody there can open. Every caller of `DocumentStore::create()` that passes a `$parent` passes `'team_id' => $parent->team_id` with it - `Navigator::createDocument()`, `Navigator::importHere()` and `Documents\Index::createDocumentAtLocation()`.


## Pictures from before R2-1 (R2-9 / S-13)
`php artisan documents:privatise-images --dry-run` counts the documents still pointing at `/storage/...` pictures; without `--dry-run` it copies each picture into the document's private media (DocumentMedia), saves the document through DocumentStore (no version cut; open editors follow) and rewrites the same address in its version history. `--delete-public` then deletes files in the public `document-images` folder that no document or version points at any more - on its own run, after checking the documents. Run on the host after a backup.

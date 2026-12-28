---
paths:
  - 'resources/views/**'
  - 'resources/css/**'
  - 'resources/js/**'
  - 'public/sw.js'
---

# Views

This file covers the CHROME as a whole, not just Blade: `resources/css/shell.css` and `resources/css/paper.css` carry the tokens and the breakpoints described here, and `resources/js/shell.js` carries the panel behaviour. `resources/js/editor/**` also has .ai/rules/editor.md, which is the more specific of the two and wins where they touch.

## The shell is "Fair Copy": the token table, and colour never appears as a literal
The shell is **Fair Copy** (docs/superpowers/specs/2026-09-11-dot-doc-fair-copy-redesign-design.md, design note docs/design/2026-09-11-fair-copy-design-note.md). It REPLACED "Two Inks on a Desk" for Dot.Doc in Tasks 1-3 of that phase; Two Inks is not retracted as an ecosystem pattern (it is right for control-room products like Dot.Memory) but nothing in this repo should reach for it again. `--desk`, `--desk-raised`, `--rule`, `--text`, `--text-2`, `--signal`, `--good`, `.lamp`, `.readout`, `.ledger*`, `.status-line`, `.status-item`, `.desk`, `.rail-initial` and `<x-shell.lamp>` no longer exist — a view that names one is a view written against the retired system.

Chrome colour NEVER appears as a literal in a view: every one is a CSS custom property declared once in resources/css/shell.css. **`:root` is DAY** (a writing tool opens on paper), night is `html.dark`. The names are exactly:

| Token | Role |
|---|---|
| `--ground` | app background behind the page |
| `--surface` | panels, dock, rail, top bar |
| `--surface-raised` | raised chrome: sheets, menus, the palette, fields, buttons |
| `--ink` / `--ink-soft` | primary text / secondary text and placeholders |
| `--line` | the ONLY rule colour, used sparingly, never as a grid |
| `--accent` / `--accent-soft` | links, active states, selected rows — the signature ink-green |
| `--danger` | errors and destructive actions |
| `--paper` / `--paper-ink` / `--paper-shadow` | the document sheet; these do NOT invert (see below) |
| `--marker` / `--marker-bg` / `--marker-chrome` | the machine's ink in the document / in the chrome |
| `--font-display` / `--font-chrome` / `--font-sheet` / `--font-sheet-head` | Roboto, self-hosted from `public/dot-ui/fonts/roboto` (R-52: one face across the Dot ecosystem) |
| `--font-mono` | the system monospace stack (`ui-monospace`, SF Mono, Menlo, Consolas), only where figures must line up |
| `--t-micro|body|lede|title|display` | 12/15/19/25/33px |
| `--s1..--s6` | 4/8/12/20/32/56px |
| `--r-control` / `--r-canvas` | 8px on anything you click, 12px on the canvas |
| `--rail-w` / `--dock-w` / `--topbar-h` | 268 / 340 / 52px |

`--paper` and `--paper-ink` do not invert on purpose: `App\Styles\CssBuilder` writes `.paper{background:#fff}` and colours every document element from `--doc-ink`, and Document Styles are out of scope for chrome work — a night `--surface-raised` on the sheet puts light chrome ink on a white page. `--marker` is the machine's ink IN the document (on white, both modes); `--marker-chrome` is the same ink in the chrome, and it is the one that flips.

Night/day is a `theme` cookie (dark|light) read SERVER-SIDE in layouts/app.blade.php so there is no flash; it is written by resources/js/shell.js in plain text and is therefore listed in the encryptCookies exception in bootstrap/app.php — encrypt it and the server reads null. An EXPLICIT day choice is stamped `<html class="light">` so it beats the `@media (prefers-color-scheme: dark) { html:not(.light) }` guard, and the guest/marketing/auth pages are pinned `class="light"` because they have no night mode. **The two night guards are duplicates and must stay identical**; `FairCopyTest::test_both_night_guards_declare_the_same_tokens` compares them declaration by declaration.

## Structural rules (these replaced Two Inks' rules 1:1)

| Retired | Fair Copy |
|---|---|
| Panels share edges over a ruled grid | **Whitespace divides.** A rule appears only where two surfaces of different elevation actually touch (rail against ground, top bar against canvas) |
| Status is a `.lamp` (bordered nib) + word | Status is `<x-shell.status-word>`: a word in `--ink` plus a 6px dot in `--accent`/`--danger`/`--ink-soft`. **The tone colours are never text** — that is how the contrast gate is met by construction |
| Figures are mono, zero-padded readouts | Figures are plain numerals in the UI font (`.numeral`, `<x-shell.figure>`). No padding, no `aria-hidden` ghost digits, no exemption rows |
| `.ledger` / `.ledger-row` / `.ledger-val` | `.list` / `.list-row` / `.list-key` / `.list-sub` / `.list-val` |
| No border-radius above 4px | Radius is deliberate: **8px on interactive surfaces**, **12px on the canvas and on floating panels**. Still never the "rounded card floating in a gutter" pattern — surfaces sit flush against `--ground`/`--surface` |
| One shadow only, on the paper | **Still true.** The paper is the only thing in the product with a box-shadow: `.page-sheet`, one per page, in the editor's page view and `.paper` everywhere else. The rail, dock, sheets, menus and the contextual toolbar are all flat |
| Rails/dock collapse but default open | **Collapsed by default on the editor**, open everywhere else |
| An empty state is one sentence and one action | One sentence, then up to three actions — and the sentence NAMES what is filtering the list, so every active filter has a way out of it |

Fonts: **Roboto** for everything - display, chrome and the landing sheet - self-hosted (no external font host), since R-52 made it the one face of every Dot platform; the system monospace stack only where a column of figures genuinely has to line up, never as a motif. Fraunces, Work Sans and IBM Plex Mono were the Fair Copy faces until R-52 and must not come back (`R52TypographyTest`); Inter, Geist, Space Grotesk, Plus Jakarta Sans and Atkinson Hyperlegible are banned as before. `FairCopyTest::assertBannedFontsAreAbsent` measures the face in a FONT STACK or a WEBFONT REQUEST, not as a bare substring ("Inter" lives inside `IntersectionObserver`). A document's own faces come from its DocumentStyle and load on the document only.

**No inline `style=""` in views** (R2-6 / U-07): a one-off layout value is a class in the replacement block at the end of `shell.css` (`.u-*` for token spacing and flex, a named class for anything with a meaning such as `.comment-quote`). The only inline styles left are values computed from data - the brand kit preview's chosen colours and fonts.

Full-page Livewire views still render exactly ONE root element and editor.blade.php keeps `<style id="doc-style">` as its FIRST CHILD — see .ai/rules/livewire.md. Inside `.paper` nothing is styled from here: that belongs to the Document Style CSS (`App\Styles\CssBuilder`).

## The top bar is FIRST in .shell's DOM, and that is load-bearing
DOM order inside `.shell` is **top bar -> banner -> rail -> canvas -> dock**, matching what is on screen; the grid places every region by `grid-area`, so the order is free to say what it means. The bar was LAST for a while, on the reasoning that Tab should reach the document before the chrome. That stopped being right once both panels defaulted to COLLAPSED on the editor: a collapsed panel is `display: none` and out of the tab order, so the toggles in the top bar are the ONLY way to open either one — and last in the DOM they were a keyboard reader's first visible control and their LAST tab stop, after the entire document. The skip link is what puts the document first for anyone who wants it there.

It is also what makes the editor's floating toolbar reachable by Tab at all. `resources/js/editor/ui/bubble.js` appends that toolbar to `<body>`, which is after `.shell`; with the bar last, tabbing out of the paper landed on the bar's rail toggle, the editor blurred, and the toolbar took itself out of the tab order before focus could ever come round to it. It cannot move INTO the canvas instead: `.canvas-region` carries `container-type: inline-size`, and a container-type applies `contain: layout`, which makes that element the containing block for every absolutely AND fixed positioned descendant — so a toolbar positioned from viewport rects would land offset by the rail's width and the bar's height, and the <900px `position: fixed` sheet would measure the canvas rather than the screen. `FairCopyTest::test_the_top_bar_leads_the_shell_in_dom_order` pins the order on three routes.

## Collapsed by default, and what is allowed to expand a panel
The rail and dock are `data-panel-state="collapsed"` on the editor and expanded everywhere else (one exception: on the arrival page, `/dashboard`, the DOCK starts collapsed and the rail stays open, see "The arrival page" below), rendered SERVER-SIDE by layouts/app.blade.php so neither flashes open before resources/js/shell.js runs. A collapsed panel is `display: none`, which takes it out of the tab order — not a zero-width strip of two-letter initials.

Three ways a panel opens, and no fourth:
1. **Its toggle in the top bar** (`data-shell-panel-toggle="rail|dock"`), which TOGGLES and writes the choice to `localStorage` keyed by panel AND by context (`dotdoc.panel.<editor|page>.<rail|dock>`) — a single key carried an editor collapse onto the dashboard, defeating the default.
2. **`⌘\` / `Ctrl+\`**, the rail's own chord (`isRailShortcut`), which also toggles. It deliberately does not bow out inside a field: a chord with Cmd/Ctrl held types nothing, and the writer with a caret in the paper is exactly the person reaching for the panel.
3. **An expand trigger** — `data-shell-expand="dock"` on a control, or the `open-ai-palette` / `shell:reveal-dock` window events. Revealing is ONE-WAY: a trigger never closes a panel somebody opened on purpose. Add a control that acts INTO a panel and you give it an expand trigger rather than letting it act into a panel nobody can see.

**Below 900px both panels stop being columns**: `position: fixed; inset: var(--topbar-h) 0 0 0` — full-screen overlays starting below the top bar, so the toggle that opened one is still on screen. They are shown by `data-panel-user="open"`, which is written ONLY by shell.js and never by the server, so a panel the server rendered expanded for a desktop layout does not land on a phone already covering the page. **The breakpoint is re-evaluated when it is CROSSED, not only at load** (`watchOverlayBreakpoints()` / `panelStateAtWidth()`): a window dragged narrow, or a tablet rotated, applies the same rule again, falling back to the state the server rendered when nothing is stored. A resize never WRITES the stored preference — that is a choice, and pressing the toggle at a narrow width still stores as it does at any other width. Each carries a `.panel-overlay-head` close control that is the SAME `data-shell-panel-toggle` hook as the top bar's — one source of truth, one keyboard path. The dock crosses over earlier, at 1180px, where there is still room for the rail, and its close control starts there too: wherever a panel is fixed OVER the canvas it carries its own way out, rather than leaving the only control on the bar behind it. At the same 900px breakpoint the floating contextual toolbar becomes a bottom-anchored sheet; the `!important` on its `left`/`top` is load-bearing, because resources/js/editor/ui/bubble.js writes those two as INLINE styles and that file is out of scope for chrome work.

## A sheet renders INSIDE the page behind it, so its landmarks need their own names
A sheet is not a new document: `resources/views/livewire/documents/location-picker.blade.php` renders inside `documents/index.blade.php`, which already carries `<nav aria-label="Folder path">`. Two `<nav>` landmarks with the SAME name are two rows a screen reader cannot tell apart in its landmark list, so the picker's is `aria-label="Destination folder path"` — pinned from both sides by `SmartSaveTest::test_the_sheet_embeds_the_location_picker_and_names_the_destination`, which asserts both labels are present. Any landmark (`nav`, `aside`, `form`, `section[aria-label]`) added to a sheet, panel or partial gets a name that says WHICH one it is, not what kind of thing it is.

## Contrast is measured on RENDERED PAIRS, not on token pairs
`node scripts/design/contrast-dom.mjs` is the gate, and it must print ALL PASS.
A token table — every text token against `--ground` and `--surface` — cannot see
the failures that actually ship, because they are not token pairs: they are one
rule's colour landing on another rule's fill (`.micro {color: var(--ink-soft)}`
inside `.btn-primary {background: var(--accent)}` measured 1.00:1 in the first
pass of the retired system). The script therefore models the cascade: it reads
`:root` (day) and `html.dark` (night) into two token maps, parses every rule in
shell.css and paper.css (expanding `:is(a, b) c` into the selectors it stands
for, and splitting selector lists on TOP-LEVEL commas only — a naive
`split(',')` cuts `:is()` lists in half and then silently matches nothing), and
for each declared {ink inside surface} pair resolves the WINNING declaration: a
descendant rule `<surface> <ink>` beats the bare `<ink>` rule,
`inherit`/`currentColor` resolve to the surface's own `color`, and
`color-mix(... N%, transparent)` is composited over what is behind it. Text
floor 4.5:1, non-text marks 3:1. **Fair Copy has no exempt rows** — the ghosted
padding zero that was the single documented exemption went with the mono readout
it decorated. Adding a surface or an ink means adding it to `GROUND` / `INKS` /
`INVERTED` / `MARKS` in that script. Prove the harness is live with `--canary`,
which deletes the inverted-surface rule and must report failures.

## Self-coloured classes inside inverted surfaces INHERIT
`.micro`, `.status-word`, `.list-sub`, `.list-val`, `.field-hint`, `.field-label`,
`.numeral` and the rest each pin a colour token measured against `--ground` /
`--surface`. Put one inside a surface that INVERTS — `.btn-primary`,
`.tool.is-on`, `.tag[aria-pressed='true']`, `.dotdoc-panel-row.is-active`,
`.dotdoc-bubble-btn.is-active`, or anything marked `.inverted` — and that pinned
colour lands on top of the inverted fill at 1.00:1. That is exactly how the
dock's flagship CTA shipped with an invisible `⇧⌘K`. The rule is written once,
in resources/css/shell.css ("INVERTED SURFACES") and mirrored in paper.css for
the palette and bubble rows: inside an inverted surface every one of those
classes takes `color: inherit`, and a status dot is painted from `currentColor`.
**Adding a new inverted surface means adding it to BOTH `:is(...)` lists AND to
`INVERTED` in the contrast script**; adding a new self-coloured class means
adding it to the inner list and to `INKS`.

## GATE before calling a shell change done, both modes AND both breakpoints
1. Render each inner page to public/__design/&lt;page&gt;-&lt;night|day&gt;.html from a THROWAWAY PHPUnit test (call `$this->withVite()` — Tests\TestCase disables Vite globally), inline resources/css/shell.css + paper.css, and SUBSTITUTE every `var(--token)` with the literal that mode resolves it to. The detector does not resolve custom properties, so an un-substituted file scans as an empty page and reports nothing. Strip CSS comments before parsing the token block — a comment containing a `{` ends the block match early and leaves every later token unresolved. Do NOT inline the built Tailwind bundle: it is compiled from every view in the project and reports rules the page never renders.
2. `node /Users/sakhilebhayi/Dot/impeccable/cli/bin/cli.js detect public/__design/<file>.html` must print nothing for every page × mode. Canary it (drop `Inter` into `--font-chrome`) to prove the run is not vacuous. URL/browser-mode scanning needs puppeteer, which this project does not carry — which is also why there are no screenshot files in any report.
3. Render each page a SECOND time with the `@media (max-width: 900px)` and `(max-width: 1180px)` blocks flattened into unconditional rules, and scan those too — it is the layout most of the product's readers are on. Be honest about what this buys: the detector reads declarations INSIDE an at-rule as well as outside it, so a text-level rule (`overused-font` and the rest) finds nothing in the flattened render it would have missed in the wide one — measured in Task 3's fix round by injecting a banned face into a rule that only applies below 900px and watching BOTH variants report it. The flattened pass is for any rule that reasons about which layout is in FORCE, and it is cheap; it is not a second opinion on fonts or colour.
4. `node scripts/design/contrast-dom.mjs` prints ALL PASS, and `--canary` proves it is not vacuous. Measuring by eye, or measuring token pairs only, does not count.
5. Delete the throwaway test and public/__design/ before committing; neither is ever committed.

## A modal can render correctly and still be completely invisible, below 1180px
`.scrim` (shell.css, the class every modal dialog in the product shares - the
smart-save sheet, the AI result sheet, notifications, etc.) and `.dock`/`.rail`
carry the SAME `z-index: 60` - fine above the 1180px breakpoint, where
`.dock`/`.rail` are ordinary CSS-grid children with no `position` or `z-index`
of their own at all, but NOT below it: `@media (max-width: 1180px)` (and the
900px rule below it) turns `.dock`/`.rail` into `position: fixed` overlays,
at that same `z-index: 60`. Two `position: fixed` elements at an EQUAL
z-index paint in DOM order, and `.dock` sits after wherever a modal's own
markup happens to be mounted (`<livewire:documents.ai-assistant>`, e.g., is
inside `.editor`, itself before `.dock` in the `.shell` grid) - so the panel
paints OVER the modal, not the other way around. Confirmed live: opening the
dock and triggering a Quick Pass action produced a fully-populated, correctly
state-managed `.scrim` (verified via its own `wire:snapshot` - `showResult:
true`, the mock result text, everything correct) that was completely
invisible on screen, at and below that breakpoint, with no error, no console
warning, nothing - the feature looked simply dead. Above 1180px the identical
click worked and was visible every time, which is what made this easy to
miss in normal desktop testing. Fixed by giving `.scrim` `z-index: 100` -
higher than `.dock`/`.rail` can ever reach, at any width, rather than relying
on a DOM-order tiebreak that depends on which page's markup a given modal
happens to be mounted inside. A modal must outrank a persistent panel
outright, not conditionally on where it was declared.

## An element switched with the `hidden` attribute needs its own `[hidden]` rule when its class sets `display`
The browser's own stylesheet hides `[hidden]` with `display: none`, and ANY author rule that sets `display` on the element beats it, whatever its specificity: a class that makes an element `display: flex` or `inline-flex` leaves it on screen with the attribute set, and nothing reports it. Two places switch with the attribute and each carries the rule beside the class: the editor's notice bar (`.doc-notice[hidden], .doc-notice [hidden] { display: none; }` in `resources/css/shell.css`; the rows are `display: flex`, and without the rule every notice shows all the time) and the floating toolbar (`.dotdoc-bubble[hidden]`, `.dotdoc-bubble-row[hidden]` in `resources/css/paper.css`). The notice bar uses the attribute instead of `x-show` on purpose - Alpine applies a later `x-show` change only inside an animation frame, and the bar is `wire:ignore` so that a Livewire morph cannot rewrite the attribute: see "Notices with actions live in the notice bar" in `.ai/rules/livewire.md`. `EditorSyncWiringTest` fails when the notice bar's rule is missing. Give anything else that is hidden this way a rule of its own, next to the rule that sets its `display`.

## Tailwind is v4, configured in CSS, and every v4 default that moves a pixel is put back
The build is Tailwind CSS 4 through `@tailwindcss/vite` (vite.config.js); there is no tailwind.config.js, no postcss.config.js and no autoprefixer. Everything that used to be config lives in `resources/css/app.css`: `source(none)` plus five `@source` lines (the old `content` globs and nothing wider - v4's automatic detection would scan app/, docs/ and tests/), `@plugin` for forms and typography, `@theme` for the fonts and the `var()` colour names, and `@custom-variant dark (&:where(.dark, .dark *))` so night stays the `dark` class on `<html>`. The v3 palette hex values (v4 moved to oklch) are in `resources/css/tailwind-v3-palette.css`. **The cascade order is the v3 one on purpose:** `shell.css` is imported into the `base` layer BEFORE Tailwind's preflight (`@import './shell.css' layer(base)`), utilities sit above it, and `paper.css` stays its own unlayered entry loaded after Tailwind. Do not move the shell out of the base layer or wrap paper.css in one: an unlayered shell would beat every utility, and a layered paper would lose to them.

The compensations in app.css, each of which keeps a v3 behaviour that v4 changed (the migration's rule is NO visual change; fix a difference here, never by redesigning):

| v4 default | Put back |
|---|---|
| Default border colour is `currentColor` | `*, ::before, ::after, ::backdrop { border-color: #e5e7eb }` (v3 gray-200). The native file button is left out on purpose |
| Buttons use `cursor: default` | `button, [role=button] { cursor: pointer }` and `:disabled { cursor: default }` |
| Placeholder is `currentColor` at 50% | `input::placeholder, textarea::placeholder { color: #9ca3af }` (v3 gray-400) |
| Preflight dropped `body { line-height: inherit }` | restored: shell.css sets `body { line-height: 1.55 }` and relies on preflight overriding it (the leading is on `.shell` and `.scrim`) |
| `*` resets padding, which hit `<option>` and the file input's native button | `option { padding: 0 2px 1px }`; `::file-selector-button` gets its padding, `2px outset` border, `buttonface`/`buttontext` back |
| `hover:` only applies under `@media (hover: hover)` | `@custom-variant hover (&:hover)` |
| `ring` is 1px `currentColor` (v3: 3px blue-500 at 50%) | `--default-ring-width` / `--default-ring-color` in `@theme` |
| `shadow-sm`, `shadow`, `rounded-sm`, `rounded`, `blur-sm`, `blur` moved one step | the v3 values under the v3 names in `@theme`, because markup we do not own (Laravel's and Livewire's pagination view, Jetstream) still says `shadow-sm`. Do not rename them in views |
| `outline-none` became `outline-style: none` | plain rules (in the utilities layer, after the generated ones) restore the transparent 2px outline |
| `transition` / `transition-colors` also animate `outline-color` and the gradient variables | the v3 property lists, plus translate/scale/rotate which v4 uses instead of `transform` |
| `font-mono` | Atkinson Hyperlegible Mono, declared with `@theme inline` and NOT as `--font-mono`: shell.css, the welcome page and the guest layout each define their own `--font-mono` (IBM Plex Mono) and a shared name would swap the font under the utility and under `code`/`pre` |

Two things v4 does differently that a view can trip over, neither compensated globally: (1) a `text-*` size now takes its line-height from `--tw-leading`, so `leading-*` wins over a RESPONSIVE size (`text-3xl sm:text-4xl leading-tight` used to take `sm:text-4xl`'s own line-height from the breakpoint up; it now keeps `leading-tight`). welcome.blade.php carries the explicit `sm:leading-*` that restores the v3 look; give any new element the leading it should have at each breakpoint. (2) `space-*` and `divide-*` put the margin or border on every child but the LAST instead of every child but the first, so a hidden last child leaves a trailing gap; nothing rendered uses them (only Jetstream's unpublished stubs do).

Other v4 notes: `bg-opacity-*` and `ring-opacity-*` no longer exist (use `bg-gray-200/25`); `flex-shrink-*` / `flex-grow-*` are `shrink-*` / `grow-*`; the `!` important marker goes last (`grid!`). The typography plugin pins `postcss-selector-parser@6.0.10`, which `npm audit` flags; package.json `overrides` pins it to ^7.1.6 so `npm audit --audit-level=moderate` is clean. Leave the override in place until `@tailwindcss/typography` itself moves.

## The service worker never touches a non-GET request and never keeps a save for later
`public/sw.js` caches pages and static files, and that is all. Every same-origin request that is not a GET goes to the network untouched (the editor's sync poll and its unload beacon are POSTs, and the Cache API cannot store one); a Livewire request is passed straight to the network and, offline, FAILS as a network error, exactly as it would with no service worker. Do not queue a failed Livewire request, answer it with a made-up body, or replay it later: the worker used to do all three, the made-up `{effects: [], components: []}` body made Livewire throw and never release the request (every later action on the page, saving included, hung until reload), and a replayed save is a whole-document copy from before the connection dropped, sent behind the page's back over whatever anybody saved since. Text typed offline is protected by the offline draft (`resources/js/offline.js`), and the editor page sends it itself once it is back online (the `app-online` listener calls `backOnline()` in `resources/js/editor/sync/host.js`, which sends it through `resendIfOwed()`). The worker does not use IndexedDB at all; the `dotdocs-offline` database belongs to `offline.js`. Covered by `tests/js/sw.test.js`.

## The arrival page (/dashboard) has exactly one primary action and reads one company
`resources/views/dashboard.blade.php` is where a person lands after signing in through InfoDot (R-50). Its rules, pinned by `tests/Feature/Shell/LandingTest.php`:

- **One element carries `data-primary-action`, and it is the only `.btn-primary` on the page**: "Start a new document", linking to `documents.index?new=1`, where `Index::mount()` opens the smart-save sheet (the same convention as `?gallery=1`). Anything added to this page is a `.link` or a plain `.btn`. The dock starts collapsed here for the same reason, and its empty-state "Open a document" is a plain `.btn`.
- **The logo is the original file** (`public/images/logo.png` by day, `logo-light.png` at night, swapped by CSS, never recoloured or redrawn). The test compares both files' SHA-256.
- **Every title, name and figure comes from `App\Http\Controllers\LandingController`, which reads the person's CURRENT company only.** The page it replaced listed by `owner_id`, so a member of two companies saw the other company's titles. Do not add a query to this page that does not go through `inCompany()`.
- **No invented numbers.** The counts are one sentence (`.landing-tally`), each figure appears only when it is above zero, and with no documents the page says so and states no figure at all.
- **The sheet** (`.landing-sheet`) is the newest document on `--paper` / `--paper-ink` (which do not invert), in the document's own faces (`--font-sheet`, `--font-sheet-head`). It has NO shadow: `.paper` still owns the product's only one.
- **Motion is one entrance, transform only.** An opacity entrance left the page blank in a tab that had painted but was not yet running animations.
- The way back is two links, "InfoDot" and "Platforms", built from `config('ecosystem.platforms.infodot.url')`.


## A live region is always in the page; only its words change (R2-12)
A region that arrives together with its text (an `@error` block wrapping `role="alert"`, a `wire:loading` element carrying `role="status"`, an alert inside an `x-show` button) is not reliably announced. Render the region on every render and put the condition INSIDE it: `<p class="field-error" id="x-error" role="alert">@error('x'){{ $message }}@enderror</p>` (an empty `.field-error` is taken out of the flow but stays in the accessibility tree), `<p class="sr-only" role="status"><span wire:loading wire:target="...">Working</span></p>` beside an `aria-hidden` visual, and an Alpine-written region under `wire:ignore`. `<x-input-error field="...">` does this for you. Autosave outcomes are polite (`role="status"`), said once per settled change (`createSaveAnnouncer()` in `resources/js/shell.js`), and the rail outline is navigation, not a live region. The sign-in pages carry one alert, the `<x-validation-errors>` summary, which takes the focus on load (`resources/js/app.js`); their field messages use `:announce="false"`. Pinned by `R212AccessibilityTest` and `tests/Browser/specs/j-reach-a11y.spec.ts`, whose axe gate fails on moderate and above with the best-practice rules on.

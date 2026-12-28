---
paths:
  - 'app/Styles/**'
---

# Styles

## Style tokens drive Outline numbering rules via DocumentStore::fill()
App\Styles\StyleEngine and CssBuilder only turn a DocumentStyle into CSS/resolution - they do not touch numbering. The numbering.headings/startLevel/maxLevel/figures keys inside a DocumentStyle tokens array are read by App\Documents\DocumentStore::fill() (NOT by StyleEngine): it resolves $doc->resolvedStyle() ?? DocumentStyle::resolve("report") and passes $style?->tokens["numbering"] ?? [] as the $rules argument to Outline::build(). So changing a style numbering-heading-case behavior (e.g. none vs decimal, maxLevel) is a DocumentStyleSeeder::STYLES token edit, not an Outline or StyleEngine code change - Outline::build() stays generic and unaware of DocumentStyle. StyleEngine::resolve() has its own separate in-memory fallback (unseededReportFallback(), built from DocumentStyleSeeder::STYLES["report"]) purely so the editor view (typed to return non-null DocumentStyle) does not crash against a database with no seeded document_styles rows - DocumentStore::fill() uses the plain nullable DocumentStyle::resolve() chain instead and tolerates a null style via $style?->tokens[...] ?? [] (Outline::build() defaults to decimal numbering when rules is []). Keep both fallbacks in sync with DocumentStyleSeeder::STYLES["report"] if that entry changes.

## Bullets, numbers and tick boxes come from CssBuilder::listRules(), in every mode
Tailwind's preflight sets `list-style: none` and no padding on every `ul` and `ol`, so a list inside `.paper` has no marker unless the document's style gives it one. The rules are the same for canvas, share and print, so the editor counts the pages the PDF prints. A task list has two shapes: `ul[data-type="taskList"]` with a `<label><input>` in the editor, and `ul.tasks` with only `li[data-checked]` from HtmlRenderer, which gets a drawn box. Both shapes must stay in every mode, because a shared link and an HTML download style the renderer's markup with 'canvas'. Do not put list rules in paper.css: it does not reach the PDF. A task item stays a block (not flex), so pagination can break inside it.

<?php

namespace App\Http\Controllers;

use App\Documents\Render\NumberedRender;
use App\Documents\Render\RenderContext;
use App\Models\Document;
use App\Models\DocumentTemplate;
use App\Styles\StyleEngine;
use App\Support\SignedIn;
use Illuminate\Http\Response;

/**
 * Connected template library T5: a template drawn the way the published page draws a document - its JSON numbered
 * and rendered by NumberedRender, styled by its own Document Style in 'share' mode - inside the gallery's preview
 * frame. The template is found through visibleTo(), the gallery's own rule, so a guessed id is a 404 and a retired
 * template is not shown. Nothing is saved: the document it is drawn into is never stored.
 */
class TemplatePreviewController extends Controller
{
    use SignedIn;

    public function __construct(private NumberedRender $numbered, private StyleEngine $styles) {}

    public function __invoke(int $template): Response
    {
        $user = $this->actor();
        $row = DocumentTemplate::query()->visibleTo($user)->whereKey($template)->firstOrFail();

        $document = new Document([
            'title' => $row->name,
            'style_key' => $row->style_key ?: 'report',
            'page_setup' => is_array($row->page_setup) ? $row->page_setup : null,
        ]);
        $document->content_json = $row->contentJson();
        $team = $user->currentTeam;
        if ($team !== null) {
            $document->team()->associate($team);
        }

        return response()->view('documents.template-preview', [
            'template' => $row,
            'body' => $this->numbered->html($document, RenderContext::share()),
            'styleCss' => $this->styles->css($this->styles->resolve($document), 'share'),
        ])->header('Cache-Control', 'private, no-store');
    }
}

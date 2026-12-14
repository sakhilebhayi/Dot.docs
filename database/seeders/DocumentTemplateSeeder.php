<?php

namespace Database\Seeders;

use App\Documents\Render\HtmlRenderer;
use App\Documents\Render\RenderContext;
use App\Models\DocumentTemplate;
use Illuminate\Database\Seeder;

/**
 * The four general templates from the first release (resume, project proposal, meeting notes, blog post). Like the
 * starter set they belong to no account (created_by is null), and they carry the template standard (T1).
 */
class DocumentTemplateSeeder extends Seeder
{
    public function run(): void
    {
        self::publish();
    }

    /**
     * Makes any of the four that are missing and brings the rest up to date. Live Docs never had them: they used to be
     * made only when an account existed to own them, and production was set up without this seeder. A migration calls
     * this, since the deploy runs migrations only.
     */
    public static function publish(): void
    {
        foreach (self::templates() as $template) {
            $existing = self::find($template);

            if ($existing === null) {
                DocumentTemplate::create(array_merge($template, ['created_by' => null]));
            } else {
                $existing->fill(self::keepingIds($existing, $template))->save();
            }
        }
    }

    /**
     * Brings the rows that already exist up to date (the standard, and the project proposal's budget in rand) without
     * making any that are missing. The deploy runs migrations only, so a migration calls this.
     */
    public static function upgradeExisting(): void
    {
        foreach (self::templates() as $template) {
            $existing = self::find($template);
            $existing?->fill(self::keepingIds($existing, $template))->save();
        }
    }

    /**
     * Block ids are new on every import: when a row's content differs only in its ids, its own content is kept, so a
     * second run writes nothing (as the starter set does).
     *
     * @param  array<string, mixed>  $template
     * @return array<string, mixed>
     */
    private static function keepingIds(DocumentTemplate $existing, array $template): array
    {
        if (is_array($existing->content_json) && StarterTemplateSeeder::withoutIds($existing->content_json) === StarterTemplateSeeder::withoutIds($template['content_json'])) {
            $template['content_json'] = $existing->content_json;
            $template['content'] = app(HtmlRenderer::class)->render($existing->content_json, RenderContext::share());
        }

        return $template;
    }

    /** @param  array<string, mixed>  $template */
    private static function find(array $template): ?DocumentTemplate
    {
        return DocumentTemplate::where('is_global', true)->where('template_key', $template['template_key'])->first()
            ?? DocumentTemplate::where('is_global', true)->whereNull('template_key')->where('name', $template['name'])->first();
    }

    /**
     * The four, with what each one sets itself. Their text is authored as Markdown under resources/templates/ and
     * imported the way the starter set is (rewritten from thin HTML placeholders on 2026-12-14).
     *
     * @var list<array{key:string,file:string,name:string,category:string,description:string,style_key:string,jurisdiction:string,processes:list<string>,stages:list<string>}>
     */
    public const TEMPLATES = [
        [
            'key' => 'professional-resume',
            'file' => 'professional-resume.md',
            'name' => 'Professional resume',
            'category' => 'resume',
            'description' => 'A two-page CV: summary, work experience with results, education, skills, notice period and references, with guidance on what to leave out.',
            'style_key' => 'minimal',
            'jurisdiction' => 'any',
            'processes' => [],
            'stages' => [],
        ],
        [
            'key' => 'project-proposal',
            'file' => 'project-proposal.md',
            'name' => 'Project proposal',
            'category' => 'proposal',
            'description' => 'Ask for approval inside the business: the problem, the proposal and options, success measures, plan, budget in rand, risks and the decision asked for.',
            'style_key' => 'proposal',
            'jurisdiction' => 'ZA',
            'processes' => [],
            'stages' => ['manage', 'grow'],
        ],
        [
            'key' => 'meeting-notes',
            'file' => 'meeting-notes.md',
            'name' => 'Meeting notes',
            'category' => 'notes',
            'description' => 'The minutes that follow the meeting agenda: who was there, last time\'s actions, decisions and the reasons for them, new actions with a name and a date, and sign-off.',
            'style_key' => 'corporate',
            'jurisdiction' => 'any',
            'processes' => ['running-the-weekly-staff-meeting', 'holding-board-and-shareholder-meetings'],
            'stages' => ['manage'],
        ],
        [
            'key' => 'blog-post',
            'file' => 'blog-post.md',
            'name' => 'Blog post',
            'category' => 'blog',
            'description' => 'A post that answers one question a customer asks: a planning table, a searchable title, short parts under subheadings, one next step and a check before publishing.',
            'style_key' => 'marketing',
            'jurisdiction' => 'any',
            'processes' => [],
            'stages' => ['grow'],
        ],
    ];

    /** @return list<array<string, mixed>> */
    private static function templates(): array
    {
        $starter = app(StarterTemplateSeeder::class);
        $renderer = app(HtmlRenderer::class);

        return array_map(function (array $template) use ($starter, $renderer): array {
            $json = $starter->json($template['file']);

            return array_merge([
                'name' => $template['name'],
                'category' => $template['category'],
                'description' => $template['description'],
                'style_key' => $template['style_key'],
                'page_setup' => ['size' => 'A4', 'orientation' => 'portrait'],
                'is_global' => true,
                'content_json' => $json,
                'content' => $renderer->render($json, RenderContext::share()),
            ], StarterTemplateSeeder::standard([
                'template_key' => $template['key'],
                'owner' => 'Dot.docs',
                'jurisdiction' => $template['jurisdiction'],
                'processes' => $template['processes'],
                'stages' => $template['stages'],
            ]));
        }, self::TEMPLATES);
    }
}

<?php

namespace Database\Seeders;

use App\Documents\Import\MarkdownImporter;
use App\Documents\Render\HtmlRenderer;
use App\Documents\Render\RenderContext;
use App\Documents\Schema\DocumentSchema;
use App\Models\DocumentTemplate;
use Carbon\CarbonImmutable;
use Illuminate\Database\Seeder;
use RuntimeException;

/**
 * The built-in library: global templates whose content is authored as Markdown under resources/templates/ and
 * imported here through MarkdownImporter, so the file on disk stays the editable source and the stored JSON is always
 * what the importer produces from it (variables and the `[[toc]]` marker included - see .ai/rules/documents-io.md).
 *
 * `content` is written too, as the rendered HTML: the column is NOT NULL and is still what the gallery preview and any
 * legacy reader look at, while `content_json` is the source of truth DocumentTemplate::contentJson() hands to
 * DocumentStore.
 *
 * Every template carries the template standard (T1, see standard()). A row is found by its `template_key` (the name as
 * a slug, which is also what InfoDot's template links and work orders name); a row made before the key existed is
 * found by name once and given its key. So running this twice changes nothing, and production gets the library through
 * the migration that runs it (the deploy never runs seeders).
 */
class StarterTemplateSeeder extends Seeder
{
    /** The notice legal and HR templates carry, on the template and in the document made from it. */
    public const NOT_LEGAL_ADVICE = 'A starting point, not legal advice.';

    /** The day the library was last reviewed. A fixed date, so a second run is a no-op. */
    public const REVIEWED_ON = '2026-12-12';

    /** Twelve months after the review. */
    public const REVIEW_DUE_ON = '2027-12-12';

    /** The day the customer acquisition templates (C5) were written and reviewed. */
    public const SCRIPTS_REVIEWED_ON = '2026-12-28';

    /**
     * @var list<array{key:string,file:string,name:string,category:string,description:string,style_key:string,page_setup:array<string,mixed>,jurisdiction:string,processes:list<string>,stages:list<string>,notice:?string,reviewed_on?:string}>
     */
    public const TEMPLATES = [
        [
            'key' => 'monthly-production-report',
            'file' => 'monthly-production-report.md',
            'name' => 'Monthly production report',
            'category' => 'report',
            'description' => 'Production against target for a mine or plant, with grade, safety and the next period\'s commitments.',
            'style_key' => 'mining',
            // Wide production tables read badly down a portrait page.
            'page_setup' => ['size' => 'A4', 'orientation' => 'landscape'],
            'jurisdiction' => 'ZA',
            'processes' => [],
            'stages' => ['manage'],
            'notice' => null,
        ],
        [
            'key' => 'safety-incident-report',
            'file' => 'safety-incident-report.md',
            'name' => 'Safety incident report',
            'category' => 'report',
            'description' => 'A mining safety incident write-up: details, description, immediate actions, preliminary root cause and sign-off.',
            'style_key' => 'government',
            'page_setup' => ['size' => 'A4', 'orientation' => 'portrait'],
            'jurisdiction' => 'ZA',
            'processes' => [],
            'stages' => ['manage'],
            'notice' => null,
        ],
        [
            'key' => 'board-memorandum',
            'file' => 'board-memorandum.md',
            'name' => 'Board memorandum',
            'category' => 'report',
            'description' => 'Purpose, background, discussion, financial implications, recommendation and the decision the board is asked to take.',
            'style_key' => 'executive',
            'page_setup' => ['size' => 'A4', 'orientation' => 'portrait'],
            'jurisdiction' => 'ZA',
            'processes' => [],
            'stages' => ['manage', 'grow'],
            'notice' => null,
        ],
        [
            'key' => 'one-page-business-plan',
            'file' => 'one-page-business-plan.md',
            'name' => 'One-page business plan',
            'category' => 'plan',
            'description' => 'The nine blocks on one page, the numbers in rand with break-even, the riskiest assumptions and a monthly review.',
            'style_key' => 'corporate',
            'page_setup' => ['size' => 'A4', 'orientation' => 'portrait'],
            'jurisdiction' => 'ZA',
            'processes' => ['writing-a-one-page-business-plan'],
            'stages' => ['start'],
            'notice' => null,
        ],
        [
            'key' => 'standard-operating-procedure',
            'file' => 'standard-operating-procedure.md',
            'name' => 'Standard operating procedure',
            'category' => 'procedure',
            'description' => 'One task on one page: purpose, when, who, numbered steps, what good looks like, what to do when it goes wrong, and its versions.',
            'style_key' => 'technical',
            'page_setup' => ['size' => 'A4', 'orientation' => 'portrait'],
            'jurisdiction' => 'any',
            'processes' => ['writing-standard-operating-procedures'],
            'stages' => ['grow'],
            'notice' => null,
        ],
        [
            'key' => 'company-policy-pack',
            'file' => 'company-policy-pack.md',
            'name' => 'Company policy pack',
            'category' => 'policy',
            'description' => 'Working hours and leave, conduct and discipline, use of equipment and IT, and privacy under POPIA, with sign-off and a register.',
            'style_key' => 'legal',
            'page_setup' => ['size' => 'A4', 'orientation' => 'portrait'],
            'jurisdiction' => 'ZA',
            'processes' => ['writing-the-first-company-policies'],
            'stages' => ['start'],
            'notice' => self::NOT_LEGAL_ADVICE,
        ],
        [
            'key' => 'job-description',
            'file' => 'job-description.md',
            'name' => 'Job description',
            'category' => 'people',
            'description' => 'The role, its duties, requirements each tied to a duty, and the advert drawn from it, with a privacy line for applicants.',
            'style_key' => 'corporate',
            'page_setup' => ['size' => 'A4', 'orientation' => 'portrait'],
            'jurisdiction' => 'ZA',
            'processes' => ['writing-a-job-description-and-advert'],
            'stages' => ['manage'],
            'notice' => self::NOT_LEGAL_ADVICE,
        ],
        [
            'key' => 'customer-service-procedure',
            'file' => 'customer-service-procedure.md',
            'name' => 'Customer service procedure',
            'category' => 'procedure',
            'description' => 'Response standards, answering enquiries, handling complaints, the remedies staff may offer, one log and a monthly review.',
            'style_key' => 'corporate',
            // The log has nine columns.
            'page_setup' => ['size' => 'A4', 'orientation' => 'landscape'],
            'jurisdiction' => 'ZA',
            'processes' => ['handling-a-customer-complaint', 'answering-a-customer-enquiry'],
            'stages' => ['start'],
            'notice' => null,
        ],
        [
            'key' => 'business-continuity-plan',
            'file' => 'business-continuity-plan.md',
            'name' => 'Business continuity plan',
            'category' => 'plan',
            'description' => 'Who is in charge, what an outage costs in rand, restore order, backup power, data backups, insurance and the contact list.',
            'style_key' => 'report',
            'page_setup' => ['size' => 'A4', 'orientation' => 'portrait'],
            'jurisdiction' => 'ZA',
            'processes' => ['keeping-the-business-running-through-a-power-cut-or-outage'],
            'stages' => ['manage'],
            'notice' => null,
        ],
        [
            'key' => 'company-profile',
            'file' => 'company-profile.md',
            'name' => 'Company profile',
            'category' => 'general',
            'description' => 'Who the business is, what it offers, why customers choose it, work done, people and registrations.',
            'style_key' => 'marketing',
            'page_setup' => ['size' => 'A4', 'orientation' => 'portrait'],
            'jurisdiction' => 'ZA',
            'processes' => ['choosing-and-protecting-the-business-name-and-brand'],
            'stages' => ['start'],
            'notice' => null,
        ],
        [
            'key' => 'sales-proposal',
            'file' => 'sales-proposal.md',
            'name' => 'Sales proposal',
            'category' => 'proposal',
            'description' => 'The customer\'s need, what you propose, how and when, the price in rand with VAT, payment terms and acceptance.',
            'style_key' => 'proposal',
            'page_setup' => ['size' => 'A4', 'orientation' => 'portrait'],
            'jurisdiction' => 'ZA',
            'processes' => ['finding-your-first-customers', 'bidding-for-a-government-tender'],
            'stages' => ['start', 'grow'],
            'notice' => null,
        ],
        [
            'key' => 'business-letter',
            'file' => 'business-letter.md',
            'name' => 'Business letter',
            'category' => 'letter',
            'description' => 'A formal letter. The company brand adds the letterhead with the logo, address and contact line on PDF, print and Word.',
            'style_key' => 'minimal',
            'page_setup' => ['size' => 'A4', 'orientation' => 'portrait'],
            'jurisdiction' => 'any',
            'processes' => [],
            'stages' => ['start', 'manage', 'grow'],
            'notice' => null,
        ],
        [
            'key' => 'customer-terms-and-conditions',
            'file' => 'customer-terms-and-conditions.md',
            'name' => 'Customer terms and conditions',
            'category' => 'policy',
            'description' => 'An outline of plain-language terms that keep the rights the Consumer Protection Act gives customers, with what online sales need.',
            'style_key' => 'legal',
            'page_setup' => ['size' => 'A4', 'orientation' => 'portrait'],
            'jurisdiction' => 'ZA',
            'processes' => ['writing-customer-terms-and-conditions'],
            'stages' => ['start'],
            'notice' => self::NOT_LEGAL_ADVICE,
        ],
        [
            'key' => 'capability-statement',
            'file' => 'capability-statement.md',
            'name' => 'Capability statement',
            'category' => 'general',
            'description' => 'Who you are and what you can do, in one page for a buyer or a tender: capabilities with proof, past work, and the registrations a buyer checks.',
            'style_key' => 'marketing',
            'page_setup' => ['size' => 'A4', 'orientation' => 'portrait'],
            'jurisdiction' => 'ZA',
            'processes' => ['bidding-for-a-government-tender', 'registering-on-the-central-supplier-database'],
            'stages' => ['grow'],
            'notice' => null,
        ],
        [
            'key' => 'employee-handbook',
            'file' => 'employee-handbook.md',
            'name' => 'Employee handbook',
            'category' => 'people',
            'description' => 'How the business works for its people: hours, pay, leave at the legal minimum or better, conduct, safety, harassment, discipline, personal information and leaving.',
            'style_key' => 'corporate',
            'page_setup' => ['size' => 'A4', 'orientation' => 'portrait'],
            'jurisdiction' => 'ZA',
            'processes' => ['hiring-and-onboarding-an-employee'],
            'stages' => ['manage'],
            'notice' => self::NOT_LEGAL_ADVICE,
        ],
        [
            'key' => 'partnership-or-joint-venture-agreement',
            'file' => 'partnership-or-joint-venture-agreement.md',
            'name' => 'Partnership or joint venture agreement',
            'category' => 'policy',
            'description' => 'The points partners agree before they start: contributions, profit shares, decisions, records, a partner leaving, disputes and ending it.',
            'style_key' => 'legal',
            'page_setup' => ['size' => 'A4', 'orientation' => 'portrait'],
            'jurisdiction' => 'ZA',
            'processes' => ['forming-a-partnership-or-joint-venture'],
            'stages' => ['grow'],
            'notice' => self::NOT_LEGAL_ADVICE,
        ],
        [
            'key' => 'supplier-agreement',
            'file' => 'supplier-agreement.md',
            'name' => 'Supplier agreement',
            'category' => 'policy',
            'description' => 'What to agree with a regular supplier: prices, orders, delivery, quality, invoices and payment, personal information, and how it ends.',
            'style_key' => 'legal',
            'page_setup' => ['size' => 'A4', 'orientation' => 'portrait'],
            'jurisdiction' => 'ZA',
            'processes' => ['buying-from-a-supplier', 'opening-an-account-with-a-supplier'],
            'stages' => ['manage'],
            'notice' => self::NOT_LEGAL_ADVICE,
        ],
        [
            'key' => 'meeting-agenda',
            'file' => 'meeting-agenda.md',
            'name' => 'Meeting agenda',
            'category' => 'notes',
            'description' => 'An agenda sent before the meeting, separate from the minutes: opening and quorum, last actions, decision items first, reports, and the close.',
            'style_key' => 'minimal',
            'page_setup' => ['size' => 'A4', 'orientation' => 'portrait'],
            'jurisdiction' => 'any',
            'processes' => ['running-the-weekly-staff-meeting', 'holding-board-and-shareholder-meetings'],
            'stages' => ['manage'],
            'notice' => null,
        ],
        [
            'key' => 'press-release',
            'file' => 'press-release.md',
            'name' => 'Press release',
            'category' => 'general',
            'description' => 'News for journalists: a headline, the opening paragraph that tells the whole story, a quote, what happens next, an about paragraph and a media contact.',
            'style_key' => 'marketing',
            'page_setup' => ['size' => 'A4', 'orientation' => 'portrait'],
            'jurisdiction' => 'any',
            'processes' => [],
            'stages' => ['grow'],
            'notice' => null,
        ],
        // Customer acquisition C5: the words and pages for winning customers.
        [
            'key' => 'marketing-permission-request',
            'file' => 'marketing-permission-request.md',
            'name' => 'Marketing permission request',
            'category' => 'letter',
            'description' => 'Asks somebody once whether you may send them marketing, laid out like the Information Regulator\'s Form 4, with a short version for email or WhatsApp.',
            'style_key' => 'minimal',
            'page_setup' => ['size' => 'A4', 'orientation' => 'portrait'],
            'jurisdiction' => 'ZA',
            'processes' => ['asking-permission-to-send-marketing-messages'],
            'stages' => ['grow'],
            'notice' => self::NOT_LEGAL_ADVICE,
            'reviewed_on' => self::SCRIPTS_REVIEWED_ON,
        ],
        [
            'key' => 'sales-call-guide',
            'file' => 'sales-call-guide.md',
            'name' => 'Sales call guide',
            'category' => 'procedure',
            'description' => 'One page for the phone: who you may call, an opening, three questions, your offer, answers to what people ask and how to end.',
            'style_key' => 'technical',
            'page_setup' => ['size' => 'A4', 'orientation' => 'portrait'],
            'jurisdiction' => 'ZA',
            'processes' => ['phoning-people-who-agreed-to-a-call'],
            'stages' => ['grow'],
            'notice' => self::NOT_LEGAL_ADVICE,
            'reviewed_on' => self::SCRIPTS_REVIEWED_ON,
        ],
        [
            'key' => 'introduction-request',
            'file' => 'introduction-request.md',
            'name' => 'Introduction request',
            'category' => 'letter',
            'description' => 'The words for asking a pleased customer for one introduction, a message they can pass on and a thank you.',
            'style_key' => 'minimal',
            'page_setup' => ['size' => 'A4', 'orientation' => 'portrait'],
            'jurisdiction' => 'ZA',
            'processes' => ['asking-customers-for-introductions'],
            'stages' => ['start', 'grow'],
            'notice' => null,
            'reviewed_on' => self::SCRIPTS_REVIEWED_ON,
        ],
        [
            'key' => 'referral-partner-agreement',
            'file' => 'referral-partner-agreement.md',
            'name' => 'Referral partner agreement',
            'category' => 'policy',
            'description' => 'One page for two businesses that recommend each other: who each can help, how a customer is passed on, payment if any, and how it ends.',
            'style_key' => 'legal',
            'page_setup' => ['size' => 'A4', 'orientation' => 'portrait'],
            'jurisdiction' => 'ZA',
            'processes' => ['working-with-referral-partners'],
            'stages' => ['grow'],
            'notice' => self::NOT_LEGAL_ADVICE,
            'reviewed_on' => self::SCRIPTS_REVIEWED_ON,
        ],
    ];

    public function __construct(
        private MarkdownImporter $importer = new MarkdownImporter,
        private DocumentSchema $schema = new DocumentSchema,
        private HtmlRenderer $renderer = new HtmlRenderer,
    ) {}

    /**
     * The template standard (T1) every built-in carries, with the fields one template sets itself.
     *
     * @param  array<string, mixed>  $own
     * @return array<string, mixed>
     */
    public static function standard(array $own = []): array
    {
        return array_merge([
            'version' => '1.0',
            'status' => 'published',
            'owner' => 'InfoDot library',
            'reviewed_on' => self::REVIEWED_ON,
            'review_due_on' => self::REVIEW_DUE_ON,
            'jurisdiction' => 'any',
            'qa_status' => 'passed',
            'processes' => [],
            'stages' => [],
            'notice' => null,
            'sample_data' => false,
        ], $own);
    }

    public function run(): void
    {
        foreach (self::TEMPLATES as $template) {
            $json = $this->json($template['file']);

            $row = DocumentTemplate::where('is_global', true)->where('template_key', $template['key'])->first()
                ?? DocumentTemplate::where('is_global', true)->whereNull('template_key')->where('name', $template['name'])->first()
                ?? new DocumentTemplate(['is_global' => true]);

            // Block ids are new on every import: content whose only change is its ids is left as it is, so a second
            // run writes nothing.
            if ($row->exists && is_array($row->content_json) && self::withoutIds($row->content_json) === self::withoutIds($json)) {
                $json = $row->content_json;
            }

            $row->fill(array_merge([
                'name' => $template['name'],
                'is_global' => true,
                'category' => $template['category'],
                'description' => $template['description'],
                'style_key' => $template['style_key'],
                'page_setup' => $template['page_setup'],
                'content_json' => $json,
                'content' => $this->renderer->render($json, RenderContext::share()),
                'team_id' => null,
                'created_by' => null,
            ], self::standard([
                'template_key' => $template['key'],
                'jurisdiction' => $template['jurisdiction'],
                'processes' => $template['processes'],
                'stages' => $template['stages'],
                'notice' => $template['notice'],
                ...(isset($template['reviewed_on']) ? ['reviewed_on' => $template['reviewed_on'], 'review_due_on' => CarbonImmutable::parse($template['reviewed_on'])->addMonthsNoOverflow(12)->toDateString()] : []),
            ])))->save();
        }
    }

    /**
     * A template's Markdown imported as Dot.Doc JSON, refused if it is not valid.
     *
     * @return array<string, mixed>
     */
    public function json(string $file): array
    {
        $json = $this->importer->import($this->markdown($file));

        $errors = $this->schema->validate($json);
        if ($errors !== []) {
            throw new RuntimeException("{$file} imported as invalid Dot.Doc JSON: ".implode('; ', $errors));
        }

        return $json;
    }

    /**
     * @param  array<mixed>  $node
     * @return array<mixed>
     */
    public static function withoutIds(array $node): array
    {
        unset($node['attrs']['id']);
        foreach ($node as $key => $value) {
            if (is_array($value)) {
                $node[$key] = self::withoutIds($value);
            }
        }

        return $node;
    }

    private function markdown(string $file): string
    {
        $path = resource_path('templates/'.$file);
        $markdown = is_file($path) ? file_get_contents($path) : false;

        if ($markdown === false) {
            throw new RuntimeException("Starter template source is missing: {$path}");
        }

        return $markdown;
    }
}

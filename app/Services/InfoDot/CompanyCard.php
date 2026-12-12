<?php

namespace App\Services\InfoDot;

use App\Models\Team;
use App\Models\User;
use Dot\Connect\Exceptions\ConnectUnavailable;
use Dot\Connect\Hub\Hub;
use Dot\Connect\Hub\PersonContext;
use Dot\Connect\Support\Connect;

/**
 * A business's "company card" (actionable workflows W3): the few facts from its InfoDot business profile that Docs may
 * put into a brand kit or a document made from a template.
 *
 * Owner decision: ONLY trading name, description, logo, website, contact email, contact phone, location (address),
 * registration number and VAT number. InfoDot's profile also carries the business type, industry, registration country
 * and billing country; those never leave this class, and nor does anything InfoDot adds later.
 *
 * The company is the one a local team is linked to (Team::$infodot_team_uuid), read as the person (their InfoDot uuid)
 * sees it, and only when InfoDot says the person may use that company here. Connect off, an unlinked account or team, or
 * a company InfoDot does not list for this person: an empty card, and nothing is asked.
 */
class CompanyCard
{
    /**
     * Card key => InfoDot profile field. This list is the allow-list.
     *
     * @var array<string, string>
     */
    public const FIELDS = [
        'company_name' => 'trading_name',
        'company_description' => 'description',
        'company_address' => 'location',
        'company_phone' => 'contact_phone',
        'company_email' => 'contact_email',
        'company_website' => 'website',
        'company_registration' => 'registration_number',
        'company_vat' => 'vat_number',
    ];

    /** The largest logo taken, the same 1 MB the brand page allows for an upload. */
    public const LOGO_MAX_BYTES = 1048576;

    /** @var array<string, string> sniffed type => file extension, the brand page's own list */
    public const LOGO_TYPES = ['image/png' => 'png', 'image/jpeg' => 'jpg', 'image/webp' => 'webp'];

    public function __construct(private PersonContext $context, private Hub $hub) {}

    /**
     * The card, or an empty array when there is nothing to show (InfoDot unreachable included).
     *
     * @return array<string, string|bool>
     */
    public function for(User $user, Team $team): array
    {
        return $this->read($user, $team) ?? [];
    }

    /**
     * The card; null only when InfoDot could not be reached, so a page can say so.
     *
     * @return array<string, string|bool>|null
     */
    public function read(User $user, Team $team): ?array
    {
        $ids = self::ids($user, $team);

        if ($ids === null) {
            return [];
        }

        try {
            $company = $this->context->company($ids[0], $ids[1]);
        } catch (ConnectUnavailable) {
            return null;
        }

        if (! is_array($company) || ($company['access']['allowed'] ?? false) !== true || ! is_array($company['profile'] ?? null)) {
            return [];
        }

        $profile = $company['profile'];
        $card = [];

        foreach (self::FIELDS as $key => $field) {
            $value = $profile[$field] ?? null;
            $value = is_string($value) ? trim($value) : '';

            if ($key === 'company_name' && $value === '') {
                $value = is_string($company['name'] ?? null) ? trim($company['name']) : '';
            }

            if ($value !== '') {
                $card[$key] = $value;
            }
        }

        if ($card !== [] || is_array($profile['logo'] ?? null)) {
            $card['has_logo'] = is_array($profile['logo'] ?? null);
        }

        return $card;
    }

    /**
     * The company's logo from InfoDot, checked the way the brand page checks an upload (PNG, JPEG or WebP by its bytes,
     * a real image, at most 1 MB), or null. Asked of the configured InfoDot address only, never of a URL from a
     * payload. A 404 (no logo, not allowed, or the endpoint not there yet) is simply null.
     *
     * @return array{bytes: string, extension: string}|null
     */
    public function logo(User $user, Team $team): ?array
    {
        $ids = self::ids($user, $team);

        if ($ids === null) {
            return null;
        }

        try {
            $response = $this->hub->request()
                ->accept(implode(', ', array_keys(self::LOGO_TYPES)))
                ->get('/people/'.rawurlencode($ids[0]).'/companies/'.rawurlencode($ids[1]).'/logo');
        } catch (\Throwable) {
            return null;
        }

        if (! $response->successful()) {
            return null;
        }

        $bytes = $response->body();

        if ($bytes === '' || strlen($bytes) > self::LOGO_MAX_BYTES) {
            return null;
        }

        $type = (new \finfo(FILEINFO_MIME_TYPE))->buffer($bytes);

        if (! is_string($type) || ! isset(self::LOGO_TYPES[$type]) || @getimagesizefromstring($bytes) === false) {
            return null;
        }

        return ['bytes' => $bytes, 'extension' => self::LOGO_TYPES[$type]];
    }

    /**
     * [person uuid, company uuid] when the person may be asked about this team at all.
     *
     * @return array{0: string, 1: string}|null
     */
    private static function ids(User $user, Team $team): ?array
    {
        $person = (string) $user->infodot_user_uuid;
        $company = (string) $team->infodot_team_uuid;

        if (! Connect::enabled() || $person === '' || $company === '' || ! $user->belongsToTeam($team)) {
            return null;
        }

        return [$person, $company];
    }
}

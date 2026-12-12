<?php

namespace App\Services\InfoDot;

use App\Brand\Brand;
use App\Models\Team;
use App\Models\User;

/**
 * The business details a document made from a template can be filled with (W3): the template variables
 * `company_name`, `company_description`, `company_address`, `company_phone`, `company_email`, `company_website`,
 * `company_registration` and `company_vat`.
 *
 * They come from the company card (InfoDot), with the company's brand kit laid over it: what the business chose in
 * Docs wins for the name and the contact details. Only variables the template uses are filled, only those still
 * empty, and never with an empty value, so a missing detail stays the visible `{{key}}` placeholder.
 */
class CompanyVariables
{
    /** @var list<string> */
    public const KEYS = ['company_name', 'company_description', 'company_address', 'company_phone', 'company_email', 'company_website', 'company_registration', 'company_vat'];

    /** @var array<string, string> what each variable is called on screen */
    public const LABELS = [
        'company_name' => 'Name',
        'company_description' => 'Description',
        'company_address' => 'Address',
        'company_phone' => 'Phone',
        'company_email' => 'Email',
        'company_website' => 'Website',
        'company_registration' => 'Registration number',
        'company_vat' => 'VAT number',
    ];

    /** Brand kit `contact` key => variable. */
    private const KIT_CONTACT = [
        'address' => 'company_address',
        'phone' => 'company_phone',
        'email' => 'company_email',
        'website' => 'company_website',
        'registration' => 'company_registration',
        'vat' => 'company_vat',
    ];

    public function __construct(private CompanyCard $card) {}

    /**
     * The details for this company as this person may see them.
     *
     * @return array{values: array<string, string>, from_infodot: bool, unreachable: bool}
     */
    public function for(User $user, Team $team): array
    {
        $card = $this->card->read($user, $team);
        $values = [];

        foreach (self::KEYS as $key) {
            if (is_string($card[$key] ?? null) && $card[$key] !== '') {
                $values[$key] = $card[$key];
            }
        }
        $fromInfoDot = $values !== [];

        $kit = Brand::forTeam($team);
        if ($kit !== null) {
            $own = ['company_name' => trim((string) $kit->name)];
            $contact = is_array($kit->contact) ? $kit->contact : [];
            foreach (self::KIT_CONTACT as $field => $key) {
                $own[$key] = trim((string) ($contact[$field] ?? ''));
            }
            $values = array_merge($values, array_filter($own, fn (string $value) => $value !== ''));
        }

        // A stable order, whichever source each value came from.
        $values = array_intersect_key(array_merge(array_fill_keys(self::KEYS, ''), $values), $values);

        return ['values' => $values, 'from_infodot' => $fromInfoDot, 'unreachable' => $card === null];
    }

    /**
     * The company variables a template uses, in document order.
     *
     * @param  array<string, mixed>  $json
     * @return list<string>
     */
    public static function keysIn(array $json): array
    {
        $found = [];
        $walk = function (array $node) use (&$walk, &$found): void {
            if (($node['type'] ?? null) === 'variable' && in_array($node['attrs']['key'] ?? null, self::KEYS, true)) {
                $found[$node['attrs']['key']] = true;
            }
            foreach ((array) ($node['content'] ?? []) as $child) {
                if (is_array($child)) {
                    $walk($child);
                }
            }
        };
        $walk($json);

        return array_keys($found);
    }

    /**
     * $values limited to the variables a template uses.
     *
     * @param  array<string, string>  $values
     * @param  array<string, mixed>  $json
     * @return array<string, string>
     */
    public static function usedBy(array $values, array $json): array
    {
        return array_intersect_key($values, array_flip(self::keysIn($json)));
    }

    /**
     * A document's variables with the company details added where a variable is still empty. Nothing is overwritten.
     *
     * @param  array<string, mixed>|null  $existing
     * @param  array<string, string>  $values
     * @return array<string, mixed>
     */
    public static function fill(?array $existing, array $values): array
    {
        $variables = $existing ?? [];

        foreach ($values as $key => $value) {
            if (! in_array($key, self::KEYS, true) || $value === '') {
                continue;
            }
            if (! isset($variables[$key]) || trim((string) (is_scalar($variables[$key]) ? $variables[$key] : '')) === '') {
                $variables[$key] = $value;
            }
        }

        return $variables;
    }
}

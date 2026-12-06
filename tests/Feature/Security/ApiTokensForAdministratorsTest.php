<?php

namespace Tests\Feature\Security;

use App\Models\Team;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * R-81, owner decision 6: API tokens are for the people who run the workspace. An ordinary member neither sees
 * the menu item nor reaches the page, unless they already hold a token, which they must always be able to revoke.
 */
class ApiTokensForAdministratorsTest extends TestCase
{
    use RefreshDatabase;

    private function memberOfACompany(string $role): User
    {
        $owner = User::factory()->withPersonalTeam()->create();
        $company = Team::forceCreate(['user_id' => $owner->id, 'name' => 'Acme', 'personal_team' => false]);

        $member = User::factory()->withPersonalTeam()->create();
        $company->users()->attach($member, ['role' => $role]);
        $member->forceFill(['current_team_id' => $company->id])->save();

        return $member->fresh();
    }

    public function test_an_ordinary_member_gets_no_menu_item_and_no_page(): void
    {
        $editor = $this->memberOfACompany('editor');

        $this->actingAs($editor)->get(route('profile.show'))->assertOk()->assertDontSee(route('api-tokens.index'));
        $this->actingAs($editor)->get(route('api-tokens.index'))->assertForbidden();
    }

    public function test_an_administrator_and_an_owner_keep_both(): void
    {
        $admin = $this->memberOfACompany('admin');
        $this->actingAs($admin)->get(route('profile.show'))->assertOk()->assertSee(route('api-tokens.index'));
        $this->actingAs($admin)->get(route('api-tokens.index'))->assertOk();

        $owner = User::factory()->withPersonalTeam()->create();
        $this->actingAs($owner)->get(route('api-tokens.index'))->assertOk();
    }

    public function test_a_member_who_already_holds_a_token_can_still_reach_the_page_to_revoke_it(): void
    {
        $editor = $this->memberOfACompany('editor');
        $editor->createToken('older token', ['read']);

        $this->actingAs($editor)->get(route('profile.show'))->assertOk()->assertSee(route('api-tokens.index'));
        $this->actingAs($editor)->get(route('api-tokens.index'))->assertOk();
    }
}

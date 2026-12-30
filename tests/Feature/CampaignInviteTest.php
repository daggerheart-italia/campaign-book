<?php

namespace Tests\Feature;

use App\Models\Campaign;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class CampaignInviteTest extends TestCase
{
    use RefreshDatabase;

    private User $gm;

    private User $member;

    private Campaign $campaign;

    protected function setUp(): void
    {
        parent::setUp();

        $this->gm = User::factory()->create();
        $this->member = User::factory()->create();
        $this->campaign = Campaign::factory()->create(['owner_id' => $this->gm->id]);
        $this->campaign->users()->attach($this->gm, ['role' => 'gm']);
    }

    public function test_invite_links_do_not_change_the_role_of_existing_members(): void
    {
        $this->campaign->users()->attach($this->member, ['role' => 'gm']);

        $this->actingAs($this->member)
            ->get(route('campaigns.joinByCode', $this->campaign->invite_code_player))
            ->assertRedirect(route('campaigns.show', $this->campaign));
        $this->assertSame('gm', $this->campaign->fresh()->roleOf($this->member));

        $this->campaign->users()->updateExistingPivot($this->member->id, ['role' => 'player']);
        $this->post(route('campaigns.join'), ['code' => $this->campaign->invite_code_gm]);
        $this->assertSame('player', $this->campaign->fresh()->roleOf($this->member));
    }

    public function test_removed_member_cannot_rejoin_with_previous_codes(): void
    {
        $this->campaign->users()->attach($this->member, ['role' => 'gm']);

        $this->actingAs($this->gm)
            ->delete(route('campaigns.removeMember', [$this->campaign, $this->member->id]))
            ->assertRedirect();

        foreach ([$this->campaign->invite_code_player, $this->campaign->invite_code_gm] as $oldCode) {
            $this->actingAs($this->member)
                ->get(route('campaigns.joinByCode', $oldCode))
                ->assertRedirect(route('landing'));
        }
        $this->assertFalse($this->campaign->fresh()->isMember($this->member));
    }

    public function test_only_a_gm_can_regenerate_invite_codes(): void
    {
        $this->campaign->users()->attach($this->member, ['role' => 'player']);
        $oldCodes = $this->campaign->only(['invite_code_player', 'invite_code_gm']);

        $this->actingAs($this->member)
            ->post(route('campaigns.regenerateInvites', $this->campaign))
            ->assertForbidden();
        $this->assertSame($oldCodes, $this->campaign->fresh()->only(array_keys($oldCodes)));

        $this->actingAs($this->gm)
            ->post(route('campaigns.regenerateInvites', $this->campaign))
            ->assertRedirect();
        $newCampaign = $this->campaign->fresh();
        $this->assertNotSame($oldCodes['invite_code_player'], $newCampaign->invite_code_player);
        $this->assertNotSame($oldCodes['invite_code_gm'], $newCampaign->invite_code_gm);

        $this->actingAs(User::factory()->create())
            ->get(route('campaigns.joinByCode', $newCampaign->invite_code_player))
            ->assertRedirect(route('campaigns.show', $newCampaign));
    }
}

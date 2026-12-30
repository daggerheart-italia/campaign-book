<?php

namespace Tests\Feature;

use App\Models\Campaign;
use App\Models\CampaignMap;
use App\Models\MapPin;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class CampaignMapTrashTest extends TestCase
{
    use RefreshDatabase;

    private User $gm;

    private Campaign $campaign;

    private CampaignMap $map;

    private MapPin $pin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->gm = User::factory()->create();
        $this->campaign = Campaign::factory()->create(['owner_id' => $this->gm->id]);
        $this->campaign->users()->attach($this->gm, ['role' => 'gm']);
        $this->map = CampaignMap::factory()->for($this->campaign)->create(['title' => 'Mappa cestinata', 'is_default' => true]);
        $this->pin = $this->createPin();
    }

    public function test_deleted_map_is_listed_and_restored_with_the_pins_deleted_along_with_it(): void
    {
        $deletedEarlier = $this->createPin();
        $this->actingAs($this->gm)->delete(route('pins.destroy', [$this->campaign, $deletedEarlier]));
        $this->travel(1)->minutes();
        $this->delete(route('maps.destroy', [$this->campaign, $this->map]));

        $this->get(route('campaigns.show', $this->campaign))
            ->assertSee('Mappa cestinata')
            ->assertSee(route('maps.restore', [$this->campaign, $this->map->id]));

        $this->post(route('maps.restore', [$this->campaign, $this->map->id]))->assertSessionHas('success');

        $this->assertNotSoftDeleted($this->map);
        $this->assertNotSoftDeleted($this->pin);
        $this->assertSoftDeleted($deletedEarlier);
        $this->assertTrue($this->map->fresh()->is_default);
        $this->assertDatabaseHas('campaign_sync_events', ['entity_type' => 'map', 'entity_id' => $this->map->id, 'deleted' => false]);
        $this->assertDatabaseHas('campaign_sync_events', ['entity_type' => 'pin', 'entity_id' => $this->pin->id, 'deleted' => false]);
    }

    public function test_restored_map_does_not_replace_the_current_default(): void
    {
        $otherMap = CampaignMap::factory()->for($this->campaign)->create();
        $this->actingAs($this->gm)->delete(route('maps.destroy', [$this->campaign, $this->map]));

        $this->post(route('maps.restore', [$this->campaign, $this->map->id]));

        $this->assertFalse($this->map->fresh()->is_default);
        $this->assertTrue($otherMap->fresh()->is_default);
    }

    public function test_pin_cannot_be_restored_while_its_map_is_in_the_trash(): void
    {
        $this->actingAs($this->gm)->delete(route('maps.destroy', [$this->campaign, $this->map]));

        $this->post(route('pins.restore', [$this->campaign, $this->pin->id]))->assertSessionHas('error');

        $this->assertSoftDeleted($this->pin);
    }

    public function test_map_restore_requires_a_gm_of_the_same_campaign(): void
    {
        $player = User::factory()->create();
        $this->campaign->users()->attach($player, ['role' => 'player']);
        $otherCampaign = Campaign::factory()->create(['owner_id' => $this->gm->id]);
        $this->map->delete();

        $this->actingAs($player)
            ->post(route('maps.restore', [$this->campaign, $this->map->id]))
            ->assertForbidden();
        $this->actingAs($this->gm)
            ->post(route('maps.restore', [$otherCampaign, $this->map->id]))
            ->assertNotFound();

        $this->assertSoftDeleted($this->map);
    }

    private function createPin(): MapPin
    {
        return MapPin::factory()->for($this->campaign)->create([
            'campaign_map_id' => $this->map->id,
            'created_by' => $this->gm->id,
        ]);
    }
}

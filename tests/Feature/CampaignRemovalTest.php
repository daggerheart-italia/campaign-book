<?php

namespace Tests\Feature;

use App\Models\Campaign;
use App\Models\CampaignMap;
use App\Models\MapPin;
use App\Models\SessionNote;
use App\Models\User;
use App\Models\WikiPage;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class CampaignRemovalTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    private User $coGm;

    private Campaign $campaign;

    protected function setUp(): void
    {
        parent::setUp();

        $this->owner = User::factory()->create();
        $this->coGm = User::factory()->create();
        $this->campaign = Campaign::factory()->create(['owner_id' => $this->owner->id, 'name' => 'La Caduta']);
        $this->campaign->users()->attach($this->owner, ['role' => 'gm']);
        $this->campaign->users()->attach($this->coGm, ['role' => 'gm']);
    }

    public function test_only_the_owner_can_delete_a_campaign_by_confirming_its_name(): void
    {
        $url = route('campaigns.destroy', $this->campaign);

        $this->actingAs($this->coGm)->delete($url, ['confirm_name' => 'La Caduta'])->assertForbidden();
        $this->get(route('campaigns.edit', $this->campaign))->assertDontSee('Elimina definitivamente');
        $this->actingAs($this->owner)->delete($url, ['confirm_name' => 'Altro'])->assertSessionHasErrors('confirm_name');

        $this->assertModelExists($this->campaign);
    }

    public function test_deleting_a_campaign_removes_its_contents_and_map_images(): void
    {
        Storage::fake('public');
        Storage::disk('public')->put('maps/live.png', 'image');
        Storage::disk('public')->put('maps/trashed.png', 'image');
        $map = CampaignMap::factory()->for($this->campaign)->create(['image_path' => 'maps/live.png']);
        CampaignMap::factory()->for($this->campaign)->trashed()->create(['image_path' => 'maps/trashed.png']);
        $wiki = WikiPage::factory()->for($this->campaign)->create();
        $pin = MapPin::factory()->for($this->campaign)->create(['campaign_map_id' => $map->id, 'wiki_page_id' => $wiki->id]);
        $note = SessionNote::factory()->for($this->campaign)->for($this->coGm)->create();
        $otherCampaign = Campaign::factory()->create(['owner_id' => $this->owner->id]);

        $this->actingAs($this->owner)
            ->delete(route('campaigns.destroy', $this->campaign), ['confirm_name' => 'La Caduta'])
            ->assertRedirect(route('campaigns.index'));

        foreach ([$this->campaign, $map, $wiki, $pin, $note] as $model) {
            $this->assertModelMissing($model);
        }
        $this->assertModelExists($otherCampaign);
        Storage::disk('public')->assertMissing(['maps/live.png', 'maps/trashed.png']);
    }

    public function test_members_can_leave_a_campaign_but_the_owner_cannot(): void
    {
        $url = route('campaigns.leave', $this->campaign);

        $this->actingAs(User::factory()->create())->post($url)->assertForbidden();
        $this->actingAs($this->owner)->post($url)->assertSessionHas('error');
        $this->actingAs($this->coGm)->post($url)->assertRedirect(route('campaigns.index'));

        $this->assertTrue($this->campaign->fresh()->users->contains($this->owner));
        $this->assertFalse($this->campaign->fresh()->isMember($this->coGm));
    }

    public function test_delete_and_revision_actions_are_shown_only_to_gms(): void
    {
        $player = User::factory()->create();
        $this->campaign->users()->attach($player, ['role' => 'player']);
        $wiki = WikiPage::factory()->for($this->campaign)->create();
        $pages = [
            route('wiki.show', [$this->campaign, $wiki]) => ['Spostare questa scheda nel cestino?'],
            route('campaigns.show', $this->campaign) => ['Spostare questa nota nel cestino?', 'Elimina segnaposto', 'Elimina Segnaposto', 'Cronologia Revisioni'],
        ];

        foreach ($pages as $url => $actions) {
            foreach ($actions as $action) {
                $this->actingAs($this->coGm)->get($url)->assertSee($action, false);
                $this->actingAs($player)->get($url)->assertDontSee($action, false);
            }
        }
    }
}

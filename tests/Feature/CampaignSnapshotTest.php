<?php

namespace Tests\Feature;

use App\Models\Campaign;
use App\Models\CampaignMap;
use App\Models\SessionNote;
use App\Models\User;
use App\Services\CampaignSyncService;
use Illuminate\Database\Eloquent\Factories\Sequence;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class CampaignSnapshotTest extends TestCase
{
    use RefreshDatabase;

    private User $gm;

    private Campaign $campaign;

    protected function setUp(): void
    {
        parent::setUp();

        $this->gm = User::factory()->create();
        $this->campaign = Campaign::factory()->create(['owner_id' => $this->gm->id]);
    }

    public function test_note_snapshot_returns_every_note_once_across_pages(): void
    {
        $notes = SessionNote::factory()
            ->count(CampaignSyncService::PAGE_SIZE + 5)
            ->for($this->campaign)
            ->for($this->gm)
            ->state(new Sequence(fn (Sequence $sequence): array => [
                'created_at' => now()->subDays(200 - $sequence->index),
                'is_pinned' => $sequence->index === 50,
            ]))
            ->create();

        $firstPage = $this->actingAs($this->gm)
            ->getJson(route('notes.snapshot', $this->campaign))
            ->assertJsonPath('has_more', true);
        $secondPage = $this->getJson(route('notes.snapshot', [$this->campaign, 'cursor' => $firstPage->json('next_cursor')]))
            ->assertJsonPath('has_more', false);

        $this->assertSame(
            $notes->modelKeys(),
            [...$firstPage->json('items.*.id'), ...$secondPage->json('items.*.id')]
        );
    }

    public function test_pin_sync_continues_from_the_snapshot_url_used_by_the_workspace(): void
    {
        CampaignMap::factory()->for($this->campaign)->create(['is_default' => true]);
        $page = $this->actingAs($this->gm)->get(route('campaigns.show', $this->campaign))->getContent();
        $this->assertSame(1, preg_match("/pin: '([^']*snapshot[^']*)'/", $page, $matches));

        $cursor = $this->getJson(html_entity_decode($matches[1]))->assertOk()->json('delta_cursor');

        $this->getJson(route('campaigns.syncDelta', [$this->campaign, 'entity_type' => 'pin', 'cursor' => $cursor]))
            ->assertOk()
            ->assertJsonPath('reset_required', false);
    }
}

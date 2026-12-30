<?php

namespace Tests\Feature;

use App\Models\Campaign;
use App\Models\CampaignMap;
use App\Models\MapPin;
use App\Models\User;
use App\Models\WikiPage;
use App\Models\WikiPageRevision;
use App\Services\CampaignSyncService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Mockery\MockInterface;
use RuntimeException;
use Tests\TestCase;

class CampaignHardeningTest extends TestCase
{
    use RefreshDatabase;

    private User $gm;

    private User $player;

    private Campaign $campaign;

    protected function setUp(): void
    {
        parent::setUp();

        $this->gm = User::factory()->create();
        $this->player = User::factory()->create();
        $this->campaign = Campaign::factory()->create(['owner_id' => $this->gm->id]);
        $this->campaign->users()->attach($this->gm, ['role' => 'gm']);
        $this->campaign->users()->attach($this->player, ['role' => 'player']);
    }

    public function test_player_cannot_read_or_restore_wiki_revisions(): void
    {
        $wiki = WikiPage::factory()->for($this->campaign)->create();
        $revision = WikiPageRevision::factory()->for($wiki)->create(['content' => 'Segreto rimosso']);
        $editUrl = route('wiki.edit', [$this->campaign, $wiki, 'revision' => $revision->id]);

        $this->actingAs($this->player)->get($editUrl)->assertForbidden();
        $this->post(route('wiki.restoreRevision', [$this->campaign, $wiki, $revision]))->assertForbidden();
        $this->get(route('wiki.edit', [$this->campaign, $wiki]))->assertOk();

        $this->actingAs($this->gm)->get($editUrl)->assertOk()->assertSee('Segreto rimosso');
    }

    public function test_player_cannot_change_the_default_map(): void
    {
        $map = CampaignMap::factory()->for($this->campaign)->create();

        $this->actingAs($this->player)
            ->post(route('maps.setDefault', [$this->campaign, $map]))
            ->assertForbidden();

        $this->assertFalse($map->fresh()->is_default);
    }

    public function test_emptying_the_trash_deletes_only_the_images_of_purged_maps(): void
    {
        Storage::fake('public');
        foreach (['maps/purged.png', 'maps/shared.png', 'maps/other-campaign.png'] as $path) {
            Storage::disk('public')->put($path, 'image');
        }
        CampaignMap::factory()->for($this->campaign)->create(['image_path' => 'maps/shared.png']);
        CampaignMap::factory()->for($this->campaign)->trashed()->createMany([
            ['image_path' => 'maps/purged.png'],
            ['image_path' => 'maps/shared.png'],
            ['image_path' => 'https://example.com/map.png'],
        ]);
        CampaignMap::factory()->trashed()->create(['image_path' => 'maps/other-campaign.png']);

        $this->actingAs($this->gm)
            ->post(route('campaigns.emptyTrash', $this->campaign))
            ->assertSessionHas('success');

        Storage::disk('public')->assertMissing('maps/purged.png');
        Storage::disk('public')->assertExists(['maps/shared.png', 'maps/other-campaign.png']);
    }

    public function test_map_uploads_are_limited_by_a_per_user_storage_quota(): void
    {
        Storage::fake('public');
        Storage::fake('local');
        config(['maps.storage_quota_mb' => 1]);
        Storage::disk('public')->put('maps/big.png', str_repeat('x', 700 * 1024));
        CampaignMap::factory()->for($this->campaign)->trashed()->create([
            'image_path' => 'maps/big.png',
            'created_by' => $this->player->id,
        ]);

        $this->uploadChunk($this->player, 200)->assertOk();
        $this->uploadChunk($this->player, 200)->assertJsonValidationErrors('image');
        $this->uploadChunk($this->gm, 200)->assertOk();
    }

    public function test_wiki_and_note_content_length_is_limited(): void
    {
        $tooLong = str_repeat('a', Campaign::MAX_CONTENT_LENGTH + 1);

        $this->actingAs($this->player)
            ->post(route('wiki.store', $this->campaign), ['title' => 'Lunga', 'content' => $tooLong])
            ->assertSessionHasErrors('content');
        $this->post(route('notes.store', $this->campaign), ['content' => $tooLong])
            ->assertSessionHasErrors('content');
        $this->post(route('notes.store', $this->campaign), ['content' => substr($tooLong, 1)])
            ->assertSessionHasNoErrors();
    }

    public function test_wiki_update_is_rolled_back_when_the_sync_event_cannot_be_recorded(): void
    {
        $wiki = WikiPage::factory()->for($this->campaign)->create(['content' => 'Prima']);
        $tabId = (string) Str::uuid();
        $token = $this->actingAs($this->gm)
            ->postJson(route('wiki.edit.lock', [$this->campaign, $wiki]), ['tab_id' => $tabId])
            ->json('lock_token');
        $this->mock(CampaignSyncService::class, fn (MockInterface $mock) => $mock
            ->shouldReceive('record')->once()->andThrow(new RuntimeException('Sync non disponibile')));

        $this->put(route('wiki.update', [$this->campaign, $wiki]), [
            'title' => $wiki->title,
            'content' => 'Dopo',
            'tab_id' => $tabId,
            'lock_token' => $token,
        ])->assertInternalServerError();

        $this->assertSame('Prima', $wiki->fresh()->content);
        $this->assertSame(0, $wiki->revisions()->count());
    }

    public function test_polling_one_route_does_not_consume_the_limit_of_another(): void
    {
        config(['throttle.polling' => 2, 'throttle.queue_advance' => 1]);
        $wiki = WikiPage::factory()->for($this->campaign)->create();
        $deltaUrl = route('campaigns.syncDelta', [$this->campaign, 'entity_type' => 'note']);
        $this->actingAs($this->gm);

        $this->getJson($deltaUrl)->assertOk();
        $this->getJson($deltaUrl)->assertOk();
        $this->getJson($deltaUrl)->assertTooManyRequests();

        $this->postJson(route('wiki.edit.queue.advance', [$this->campaign, $wiki]))->assertOk();
        $this->getJson(route('wiki.sync', [$this->campaign, $wiki]))->assertOk();
        $this->actingAs($this->player)->getJson($deltaUrl)->assertOk();
    }

    public function test_pin_rejects_a_null_color_and_a_trashed_map(): void
    {
        $map = CampaignMap::factory()->for($this->campaign)->create();
        $trashedMap = CampaignMap::factory()->for($this->campaign)->trashed()->create();
        $pin = MapPin::factory()->for($this->campaign)->create(['campaign_map_id' => $map->id]);

        $this->actingAs($this->player)
            ->putJson(route('pins.update', [$this->campaign, $pin]), ['color' => null])
            ->assertJsonValidationErrors('color');
        $this->putJson(route('pins.update', [$this->campaign, $pin]), ['campaign_map_id' => $trashedMap->id])
            ->assertJsonValidationErrors('campaign_map_id');
        $this->postJson(route('pins.store', $this->campaign), ['title' => 'Torre', 'x' => 1, 'y' => 1, 'campaign_map_id' => $trashedMap->id])
            ->assertJsonValidationErrors('campaign_map_id');
    }

    private function uploadChunk(User $user, int $kilobytes): TestResponse
    {
        return $this->actingAs($user)->postJson(route('maps.storeChunk', $this->campaign), [
            'upload_id' => (string) Str::uuid(),
            'index' => 0,
            'chunk' => UploadedFile::fake()->createWithContent('chunk', str_repeat('x', $kilobytes * 1024)),
        ]);
    }
}

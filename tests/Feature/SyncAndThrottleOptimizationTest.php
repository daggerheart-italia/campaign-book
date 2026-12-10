<?php

namespace Tests\Feature;

use App\Models\Campaign;
use App\Models\User;
use App\Services\CampaignSyncService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Tests\TestCase;

class SyncAndThrottleOptimizationTest extends TestCase
{
    use RefreshDatabase;

    public function test_guest_get_auth_pages_are_not_throttled(): void
    {
        for ($i = 0; $i < 15; $i++) {
            $this->get(route('login'))->assertOk();
            $this->get(route('register'))->assertOk();
            $this->get(route('password.request'))->assertOk();
        }
    }

    public function test_login_post_is_throttled_per_email_and_ip(): void
    {
        $limit = (int) config('throttle.guest_login', 10);

        for ($i = 0; $i < $limit; $i++) {
            $this->post('/login', [
                'email' => 'attacker@example.com',
                'password' => 'wrong-password',
            ])->assertRedirect();
        }

        $this->post('/login', [
            'email' => 'attacker@example.com',
            'password' => 'wrong-password',
        ])->assertStatus(429);

        // A different email from the same IP is not blocked by the first email's bucket.
        $this->post('/login', [
            'email' => 'other-player@example.com',
            'password' => 'wrong-password',
        ])->assertRedirect();

        RateLimiter::clear(md5('auth-loginattacker@example.com|127.0.0.1'));
    }

    public function test_idle_sync_delta_short_circuits_and_caches_campaign_stats(): void
    {
        $gm = User::factory()->create();
        $campaign = Campaign::create(['owner_id' => $gm->id, 'name' => 'Idle Sync']);
        $campaign->users()->attach($gm->id, ['role' => 'gm']);

        $cursor = app(CampaignSyncService::class)->createCursor($campaign->fresh());

        // First poll warms the stats cache.
        $first = $this->actingAs($gm)
            ->getJson(route('campaigns.syncDelta', [
                'campaign' => $campaign,
                'entity_type' => 'note',
                'cursor' => $cursor,
            ]))
            ->assertOk()
            ->assertJsonCount(0, 'changes')
            ->assertJsonPath('next_cursor', $cursor);

        $this->assertSame(0, $first->json('campaign_stats.notes_count'));

        // Second idle poll should neither query campaign_sync_events nor run COUNT(*) stats queries.
        DB::enableQueryLog();
        DB::flushQueryLog();

        $this->actingAs($gm)
            ->getJson(route('campaigns.syncDelta', [
                'campaign' => $campaign,
                'entity_type' => 'note',
                'cursor' => $cursor,
            ]))
            ->assertOk()
            ->assertJsonCount(0, 'changes')
            ->assertJsonPath('next_cursor', $cursor);

        $queries = collect(DB::getQueryLog())->pluck('query')->implode("\n");
        DB::disableQueryLog();

        $this->assertStringNotContainsString('campaign_sync_events', $queries);
        $this->assertStringNotContainsString('count(*)', strtolower($queries));

        // Creating a note invalidates the stats cache and produces a delta.
        $this->actingAs($gm)->post(route('notes.store', $campaign), [
            'title' => 'Nuova nota',
            'content' => 'Contenuto della sessione.',
        ])->assertRedirect();

        $afterCreate = $this->actingAs($gm)
            ->getJson(route('campaigns.syncDelta', [
                'campaign' => $campaign,
                'entity_type' => 'note',
                'cursor' => $cursor,
            ]))
            ->assertOk()
            ->assertJsonCount(1, 'changes')
            ->assertJsonPath('campaign_stats.notes_count', 1);

        $this->assertNotSame($cursor, $afterCreate->json('next_cursor'));
    }

    public function test_prune_sync_events_command_removes_old_events_and_bumps_generation(): void
    {
        $gm = User::factory()->create();
        $campaign = Campaign::create(['owner_id' => $gm->id, 'name' => 'Prune Sync']);
        $campaign->users()->attach($gm->id, ['role' => 'gm']);

        $cursor = app(CampaignSyncService::class)->createCursor($campaign->fresh());

        $this->actingAs($gm)->post(route('notes.store', $campaign), [
            'title' => 'Nota vecchia',
            'content' => 'Contenuto vecchio.',
        ])->assertRedirect();

        $this->actingAs($gm)->post(route('notes.store', $campaign), [
            'title' => 'Nota recente',
            'content' => 'Contenuto recente.',
        ])->assertRedirect();

        $events = DB::table('campaign_sync_events')
            ->where('campaign_id', $campaign->id)
            ->orderBy('id')
            ->get();

        $this->assertCount(2, $events);

        DB::table('campaign_sync_events')
            ->where('id', $events[0]->id)
            ->update(['created_at' => now()->subDays(10)]);

        $this->artisan('campaigns:prune-sync-events', ['--days' => 7])
            ->assertSuccessful();

        $this->assertDatabaseMissing('campaign_sync_events', ['id' => $events[0]->id]);
        $this->assertDatabaseHas('campaign_sync_events', ['id' => $events[1]->id]);

        $campaign->refresh();
        $this->assertSame(1, (int) $campaign->sync_generation);

        // Old cursor now triggers reset_required so the client resyncs via snapshot.
        $this->actingAs($gm)
            ->getJson(route('campaigns.syncDelta', [
                'campaign' => $campaign,
                'entity_type' => 'note',
                'cursor' => $cursor,
            ]))
            ->assertOk()
            ->assertJsonPath('reset_required', true);
    }
}

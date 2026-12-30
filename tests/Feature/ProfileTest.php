<?php

namespace Tests\Feature;

use App\Models\Campaign;
use App\Models\SessionNote;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ProfileTest extends TestCase
{
    use RefreshDatabase;

    public function test_account_page_requires_authentication(): void
    {
        $this->get(route('profile.edit'))->assertRedirect(route('login'));

        $this->actingAs(User::factory()->create())->get(route('profile.edit'))->assertOk();
    }

    public function test_password_change_requires_the_current_password(): void
    {
        $user = User::factory()->create();
        $payload = ['password' => 'nuova-password', 'password_confirmation' => 'nuova-password'];

        $this->actingAs($user)
            ->put(route('profile.updatePassword'), [...$payload, 'current_password' => 'errata'])
            ->assertSessionHasErrors('current_password');
        $this->assertCredentials(['email' => $user->email, 'password' => 'password']);

        $this->put(route('profile.updatePassword'), [...$payload, 'current_password' => 'password'])
            ->assertSessionHas('success');
        $this->assertCredentials(['email' => $user->email, 'password' => 'nuova-password']);
        $this->get(route('profile.edit'))->assertOk();
    }

    public function test_sessions_opened_with_a_previous_password_are_closed(): void
    {
        $user = User::factory()->create();
        $this->post(route('login'), ['email' => $user->email, 'password' => 'password']);
        $this->get(route('campaigns.index'))->assertOk();

        // The password changes on another device
        User::find($user->id)->update(['password' => 'nuova-password']);
        $this->app['auth']->forgetGuards();

        $this->get(route('campaigns.index'))->assertRedirect(route('login'));
    }

    public function test_account_deletion_keeps_the_notes_written_in_other_campaigns(): void
    {
        $user = User::factory()->create();
        $campaign = Campaign::factory()->create();
        $campaign->users()->attach($user, ['role' => 'player']);
        $note = SessionNote::factory()->for($campaign)->for($user)->create();

        $this->actingAs($user)
            ->delete(route('profile.destroy'), ['delete_password' => 'errata'])
            ->assertSessionHasErrors('delete_password');
        $this->assertModelExists($user);

        $this->delete(route('profile.destroy'), ['delete_password' => 'password'])
            ->assertRedirect(route('login'));

        $this->assertGuest();
        $this->assertModelMissing($user);
        $this->assertNull($note->fresh()->user_id);
        $this->actingAs($campaign->owner)->get(route('campaigns.show', $campaign))
            ->assertOk()
            ->assertSee('Autore sconosciuto');
    }

    public function test_account_that_owns_a_campaign_cannot_be_deleted(): void
    {
        $user = User::factory()->create();
        $campaign = Campaign::factory()->create(['owner_id' => $user->id]);

        $this->actingAs($user)
            ->delete(route('profile.destroy'), ['delete_password' => 'password'])
            ->assertSessionHasErrors('delete_password');

        $this->assertModelExists($user);
        $this->assertModelExists($campaign);
    }
}

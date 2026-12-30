<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Password;
use Tests\TestCase;

class PasswordResetTest extends TestCase
{
    use RefreshDatabase;

    public function test_reset_link_request_does_not_reveal_whether_an_email_is_registered(): void
    {
        Notification::fake();
        $user = User::factory()->create();

        $this->post(route('password.email'), ['email' => $user->email])->assertSessionHasNoErrors();
        $registeredStatus = session('status');
        $this->flushSession();
        $this->post(route('password.email'), ['email' => 'sconosciuto@example.com'])->assertSessionHasNoErrors();

        $this->assertNotEmpty($registeredStatus);
        $this->assertSame($registeredStatus, session('status'));
        Notification::assertSentTo($user, ResetPassword::class);
        Notification::assertCount(1);
    }

    public function test_password_reset_accepts_a_valid_token_and_gives_one_error_for_every_failure(): void
    {
        $user = User::factory()->create();
        $payload = ['password' => 'nuova-password', 'password_confirmation' => 'nuova-password'];

        $this->post(route('password.update'), [...$payload, 'email' => $user->email, 'token' => 'errato']);
        $registeredError = session('errors')->first('email');
        $this->flushSession();
        $this->post(route('password.update'), [...$payload, 'email' => 'sconosciuto@example.com', 'token' => 'errato']);
        $this->assertSame($registeredError, session('errors')->first('email'));

        $this->flushSession();
        $this->post(route('password.update'), [...$payload, 'email' => $user->email, 'token' => Password::createToken($user)])
            ->assertRedirect(route('login'));
        $this->assertCredentials(['email' => $user->email, 'password' => 'nuova-password']);
    }
}

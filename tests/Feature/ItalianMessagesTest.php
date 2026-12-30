<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ItalianMessagesTest extends TestCase
{
    use RefreshDatabase;

    public function test_validation_errors_are_in_italian(): void
    {
        $this->post(route('register'), ['name' => '', 'email' => 'x', 'password' => 'abc']);

        $this->assertSame([
            'Il campo nome è obbligatorio.',
            'Il campo email deve essere un indirizzo email valido.',
            'Il campo password deve contenere almeno 8 caratteri.',
            'La conferma del campo password non corrisponde.',
        ], session('errors')->all());
    }

    public function test_failed_login_keeps_the_email_but_not_the_password(): void
    {
        $user = User::factory()->create();

        $this->post(route('login'), ['email' => $user->email, 'password' => 'errata'])->assertSessionHasErrors('email');

        $this->assertSame(['email' => $user->email], session()->getOldInput());
    }
}

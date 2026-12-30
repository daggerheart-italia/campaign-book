<?php

use App\Models\Campaign;
use App\Models\SessionNote;
use App\Models\User;

it('tiene in alto le note fissate e conserva la bozza finché la nota non è pubblicata', function () {
    $user = User::factory()->create();
    $campaign = Campaign::factory()->create(['owner_id' => $user->id]);
    $campaign->users()->attach($user->id, ['role' => 'gm']);
    SessionNote::factory()->for($campaign)->for($user)->create(['title' => 'Fissata', 'is_pinned' => true, 'session_date' => '2026-01-01']);
    SessionNote::factory()->for($campaign)->for($user)->create(['title' => 'Recente', 'is_pinned' => false, 'session_date' => '2026-06-01']);
    $notesUrl = "/campaigns/{$campaign->id}?tab=notes";
    $form = 'form[action$="/notes"]';
    $values = "() => ['title', 'content'].map(name => document.querySelector('form[action$=\"/notes\"] [name=' + name + ']').value)";

    $page = visit('/login')
        ->type('email', $user->email)
        ->type('password', 'password')
        ->press('Entra nella Campagna')
        ->assertPathIs('/campaigns')
        ->navigate($notesUrl)
        ->assertSee('Recente');
    expect($page->script('() => [...document.querySelectorAll("h3[x-text=\"note.title\"]")].map(el => el.textContent)'))
        ->toBe(['Fissata', 'Recente']);

    $page->click('Nuova Nota di Sessione')
        ->type("{$form} input[name=title]", 'Nota in bozza')
        ->click('Markdown')
        ->type("{$form} textarea[name=content]", 'Testo in bozza.')
        ->assertSee('Bozza salvata automaticamente');

    // La bozza torna da sola, senza finestre di conferma
    $page->navigate($notesUrl)->assertSee('Bozza locale ripristinata');
    expect($page->script($values))->toBe(['Nota in bozza', 'Testo in bozza.']);

    $page->press('Salva Nota')->assertSee('Nota in bozza');
    expect($campaign->sessionNotes()->where('title', 'Nota in bozza')->count())->toBe(1);

    $page->navigate($notesUrl)->assertSee('Nota in bozza');
    expect($page->script($values))->toBe(['', '']);
    $page->assertNoJavascriptErrors();
});

<?php

use App\Models\Campaign;
use App\Models\User;

it('apre la pagina di modifica wiki senza errori js', function () {
    $user = User::factory()->create(['name' => 'Alice']);

    $campaign = Campaign::create([
        'owner_id' => $user->id,
        'name' => 'Campagna Wiki Edit',
        'system' => 'Daggerheart',
    ]);
    $campaign->users()->attach($user->id, ['role' => 'gm']);

    $wiki = $campaign->wikiPages()->create([
        'title' => 'Pagina da modificare',
        'category' => 'Lore & Storia',
        'content' => 'Contenuto iniziale.',
    ]);

    visit('/login')
        ->type('email', $user->email)
        ->type('password', 'password')
        ->press('Entra nella Campagna')
        ->assertPathIs('/campaigns')
        ->navigate("/campaigns/{$campaign->id}/wiki/{$wiki->id}/edit")
        ->assertNoJavascriptErrors()
        ->assertSee('Modifica Scheda');
});

it('salva la bozza della pagina wiki, la ripristina e la elimina dopo il salvataggio', function () {
    $user = User::factory()->create();
    $campaign = Campaign::factory()->create(['owner_id' => $user->id]);
    $campaign->users()->attach($user->id, ['role' => 'gm']);
    $wiki = $campaign->wikiPages()->create(['title' => 'Titolo originale', 'content' => 'Testo originale.']);
    $editUrl = "/campaigns/{$campaign->id}/wiki/{$wiki->id}/edit";
    $draftKey = "wiki-autosave:{$user->id}:{$wiki->id}";
    $readDraft = "() => localStorage.getItem('{$draftKey}')";
    $values = '() => ["title", "content"].map(name => document.querySelector(`form [name="${name}"]`).value)';

    $page = visit('/login')
        ->type('email', $user->email)
        ->type('password', 'password')
        ->press('Entra nella Campagna')
        ->assertPathIs('/campaigns')
        ->navigate($editUrl)
        ->assertSee('Hai il turno di modifica.');

    // Aprire e lasciare la pagina senza modifiche non crea bozze
    $page->navigate($editUrl)->assertSee('Hai il turno di modifica.');
    expect($page->script($readDraft))->toBeNull();

    $page->type('title', 'Titolo in bozza')
        ->click('Markdown')
        ->type('content', 'Testo in bozza.');

    // Lasciare la pagina salva la bozza, che viene proposta al ritorno
    $page->navigate("/campaigns/{$campaign->id}");
    expect(json_decode($page->script($readDraft), true))->toMatchArray(['title' => 'Titolo in bozza', 'content' => 'Testo in bozza.']);

    $page->script('() => sessionStorage.clear()');
    $page->navigate($editUrl);
    $page->script('() => { window.confirm = () => true; Alpine.$data(document.querySelector("[x-data^=wikiEditLock]")).restoreAutosave(); }');
    $page->assertSee('Hai il turno di modifica.');
    expect($page->script($values))->toBe(['Titolo in bozza', 'Testo in bozza.']);

    $page->press('Salva Nuova Revisione')->assertSee('Torna alla Wiki');
    // Lo script che elimina la bozza è in fondo alla pagina
    $page->script('() => document.readyState === "complete" || new Promise(resolve => window.addEventListener("load", () => resolve(true)))');
    expect($wiki->fresh()->content)->toBe('Testo in bozza.')
        ->and($page->script($readDraft))->toBeNull();
});

it('mantiene il turno di modifica dopo un errore temporaneo e lo perde se il server lo revoca', function () {
    $user = User::factory()->create();
    $campaign = Campaign::factory()->create(['owner_id' => $user->id]);
    $campaign->users()->attach($user->id, ['role' => 'gm']);
    $wiki = $campaign->wikiPages()->create(['title' => 'Pagina', 'content' => 'Testo.']);
    $heartbeatWith = fn (string $fetch): string => <<<JS
        async () => {
            const editor = Alpine.\$data(document.querySelector("[x-data^=wikiEditLock]"));
            const originalFetch = window.fetch;
            window.fetch = {$fetch};
            await editor.heartbeat();
            window.fetch = originalFetch;
            return editor.canEdit;
        }
        JS;

    $page = visit('/login')
        ->type('email', $user->email)
        ->type('password', 'password')
        ->press('Entra nella Campagna')
        ->assertPathIs('/campaigns')
        ->navigate("/campaigns/{$campaign->id}/wiki/{$wiki->id}/edit")
        ->assertSee('Hai il turno di modifica.');

    expect($page->script($heartbeatWith('() => Promise.reject(new TypeError("offline"))')))->toBeTrue()
        ->and($page->script($heartbeatWith('async () => new Response("{}", { status: 429 })')))->toBeTrue()
        ->and($page->script($heartbeatWith('async () => new Response("{}", { status: 410 })')))->toBeFalse();
});

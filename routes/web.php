<?php

use App\Http\Controllers\AuthController;
use App\Http\Controllers\CampaignController;
use App\Http\Controllers\CampaignMapController;
use App\Http\Controllers\MapPinController;
use App\Http\Controllers\ProfileController;
use App\Http\Controllers\PublicCampaignController;
use App\Http\Controllers\SessionNoteController;
use App\Http\Controllers\WikiController;
use App\Http\Controllers\WikiEditLockController;
use Illuminate\Support\Facades\Route;

// Public routes
Route::get('/', [AuthController::class, 'landing'])->name('landing');

// Public read-only campaign sharing
Route::middleware('throttle:public')->group(function () {
    Route::get('/share/{slug}', [PublicCampaignController::class, 'show'])->name('public.show');
    Route::get('/share/{slug}/wiki/{wiki}', [PublicCampaignController::class, 'wiki'])->name('public.wiki');
    Route::get('/join/{code}', [CampaignController::class, 'joinByCode'])->name('campaigns.joinByCode');
});

// Guest authentication
Route::middleware('guest')->group(function () {
    Route::get('/login', [AuthController::class, 'showLogin'])->name('login');
    Route::post('/login', [AuthController::class, 'login'])->middleware('throttle:auth-login');

    Route::get('/register', [AuthController::class, 'showRegister'])->name('register');
    Route::post('/register', [AuthController::class, 'register'])->middleware('throttle:auth-register');

    Route::get('/forgot-password', [AuthController::class, 'showForgotPassword'])->name('password.request');
    Route::post('/forgot-password', [AuthController::class, 'sendResetLink'])->middleware('throttle:auth-password')->name('password.email');
    Route::get('/reset-password/{token}', [AuthController::class, 'showResetPassword'])->name('password.reset');
    Route::post('/reset-password', [AuthController::class, 'resetPassword'])->middleware('throttle:auth-password')->name('password.update');
});

// Authenticated routes
Route::middleware('auth')->group(function () {
    Route::post('/logout', [AuthController::class, 'logout'])->name('logout');

    // Account
    Route::get('/profile', [ProfileController::class, 'edit'])->name('profile.edit');
    Route::put('/profile/password', [ProfileController::class, 'updatePassword'])->middleware('throttle:auth-password')->name('profile.updatePassword');
    Route::delete('/profile', [ProfileController::class, 'destroy'])->middleware('throttle:auth-password')->name('profile.destroy');

    // Dashboard & Campaigns
    Route::get('/dashboard', function () {
        return redirect()->route('campaigns.index');
    })->name('dashboard');

    Route::get('/campaigns', [CampaignController::class, 'index'])->name('campaigns.index');
    Route::get('/campaigns/create', [CampaignController::class, 'create'])->name('campaigns.create');
    Route::post('/campaigns', [CampaignController::class, 'store'])->name('campaigns.store');
    Route::get('/campaigns/{campaign}', [CampaignController::class, 'show'])->name('campaigns.show');
    Route::get('/campaigns/{campaign}/sync/delta', [CampaignController::class, 'syncDelta'])->middleware('throttle:polling')->name('campaigns.syncDelta');
    Route::get('/campaigns/{campaign}/edit', [CampaignController::class, 'edit'])->name('campaigns.edit');
    Route::put('/campaigns/{campaign}', [CampaignController::class, 'update'])->name('campaigns.update');
    Route::delete('/campaigns/{campaign}', [CampaignController::class, 'destroy'])->name('campaigns.destroy');
    Route::post('/campaigns/{campaign}/leave', [CampaignController::class, 'leave'])->name('campaigns.leave');
    Route::put('/campaigns/{campaign}/sharing', [CampaignController::class, 'updateSharing'])->name('campaigns.updateSharing');
    Route::get('/campaigns/{campaign}/export', [CampaignController::class, 'export'])->name('campaigns.export');

    // Invites & Joining
    Route::post('/campaigns/join', [CampaignController::class, 'join'])->name('campaigns.join');
    // GET /join/{code} is public (see top) to allow unregistered users to follow invite links.

    // GM Campaign Management (Members, Trash, Compact)
    Route::post('/campaigns/{campaign}/members/{userId}/role', [CampaignController::class, 'updateMemberRole'])->name('campaigns.updateMemberRole');
    Route::delete('/campaigns/{campaign}/members/{userId}', [CampaignController::class, 'removeMember'])->name('campaigns.removeMember');
    Route::post('/campaigns/{campaign}/invites/regenerate', [CampaignController::class, 'regenerateInvites'])->name('campaigns.regenerateInvites');
    Route::post('/campaigns/{campaign}/trash/empty', [CampaignController::class, 'emptyTrash'])->name('campaigns.emptyTrash');
    Route::post('/campaigns/{campaign}/revisions/compact', [CampaignController::class, 'compactRevisions'])->name('campaigns.compactRevisions');

    // Campaign Custom Maps
    Route::post('/campaigns/{campaign}/maps/chunks', [CampaignMapController::class, 'storeChunk'])->middleware('throttle:polling')->name('maps.storeChunk');
    Route::post('/campaigns/{campaign}/maps', [CampaignMapController::class, 'store'])->name('maps.store');
    Route::post('/campaigns/{campaign}/maps/{map}/default', [CampaignMapController::class, 'setDefault'])->name('maps.setDefault');
    Route::delete('/campaigns/{campaign}/maps/{map}', [CampaignMapController::class, 'destroy'])->name('maps.destroy');
    Route::post('/campaigns/{campaign}/maps/{map}/restore', [CampaignMapController::class, 'restore'])->name('maps.restore');
    Route::get('/campaigns/{campaign}/maps/{map}/print', [CampaignMapController::class, 'print'])->name('maps.print');

    // Wiki nested routes
    Route::get('/campaigns/{campaign}/wiki/create', [WikiController::class, 'create'])->name('wiki.create');
    Route::post('/campaigns/{campaign}/wiki', [WikiController::class, 'store'])->name('wiki.store');
    Route::get('/campaigns/{campaign}/wiki/{wiki}/sync', [WikiController::class, 'sync'])->middleware('throttle:polling')->name('wiki.sync');
    Route::post('/campaigns/{campaign}/wiki/{wiki}/edit/lock', [WikiEditLockController::class, 'acquire'])->middleware('throttle:polling')->name('wiki.edit.lock');
    Route::post('/campaigns/{campaign}/wiki/{wiki}/edit/heartbeat', [WikiEditLockController::class, 'heartbeat'])->middleware('throttle:polling')->name('wiki.edit.heartbeat');
    Route::post('/campaigns/{campaign}/wiki/{wiki}/edit/release', [WikiEditLockController::class, 'release'])->name('wiki.edit.release');
    Route::get('/campaigns/{campaign}/wiki/{wiki}/edit/state', [WikiEditLockController::class, 'state'])->middleware('throttle:polling')->name('wiki.edit.state');
    Route::post('/campaigns/{campaign}/wiki/{wiki}/edit/queue/join', [WikiEditLockController::class, 'joinQueue'])->name('wiki.edit.queue.join');
    Route::post('/campaigns/{campaign}/wiki/{wiki}/edit/queue/leave', [WikiEditLockController::class, 'leaveQueue'])->name('wiki.edit.queue.leave');
    Route::post('/campaigns/{campaign}/wiki/{wiki}/edit/queue/accept', [WikiEditLockController::class, 'acceptOffer'])->name('wiki.edit.queue.accept');
    Route::post('/campaigns/{campaign}/wiki/{wiki}/edit/queue/advance', [WikiEditLockController::class, 'advance'])->middleware('throttle:queue-advance')->name('wiki.edit.queue.advance');
    Route::post('/campaigns/{campaign}/wiki/{wiki}/edit/force-release', [WikiEditLockController::class, 'forceRelease'])->name('wiki.edit.forceRelease');
    Route::get('/campaigns/{campaign}/wiki/{wiki}', [WikiController::class, 'show'])->name('wiki.show');
    Route::get('/campaigns/{campaign}/wiki/{wiki}/edit', [WikiController::class, 'edit'])->name('wiki.edit');
    Route::put('/campaigns/{campaign}/wiki/{wiki}', [WikiController::class, 'update'])->name('wiki.update');
    Route::delete('/campaigns/{campaign}/wiki/{wiki}', [WikiController::class, 'destroy'])->name('wiki.destroy');
    Route::post('/campaigns/{campaign}/wiki/{wiki}/restore', [WikiController::class, 'restore'])->name('wiki.restore');
    Route::get('/campaigns/{campaign}/wiki/{wiki}/revisions', [WikiController::class, 'revisions'])->name('wiki.revisions');
    Route::post('/campaigns/{campaign}/wiki/{wiki}/revisions/{revision}/restore', [WikiController::class, 'restoreRevision'])->name('wiki.restoreRevision');

    // Map Pins
    Route::get('/campaigns/{campaign}/pins', [MapPinController::class, 'index'])->name('pins.index');
    Route::get('/campaigns/{campaign}/pins/snapshot', [MapPinController::class, 'snapshot'])->middleware('throttle:polling')->name('pins.snapshot');
    Route::get('/campaigns/{campaign}/maps/snapshot', [CampaignMapController::class, 'snapshot'])->middleware('throttle:polling')->name('maps.snapshot');
    Route::post('/campaigns/{campaign}/pins', [MapPinController::class, 'store'])->name('pins.store');
    Route::put('/campaigns/{campaign}/pins/{pin}', [MapPinController::class, 'update'])->name('pins.update');
    Route::delete('/campaigns/{campaign}/pins/{pin}', [MapPinController::class, 'destroy'])->name('pins.destroy');
    Route::post('/campaigns/{campaign}/pins/{pin}/restore', [MapPinController::class, 'restore'])->name('pins.restore');

    // Session Notes
    Route::get('/campaigns/{campaign}/notes/snapshot', [SessionNoteController::class, 'snapshot'])->middleware('throttle:polling')->name('notes.snapshot');
    Route::get('/campaigns/{campaign}/wiki/snapshot', [WikiController::class, 'snapshotList'])->middleware('throttle:polling')->name('wiki.list.snapshot');
    Route::post('/campaigns/{campaign}/notes', [SessionNoteController::class, 'store'])->name('notes.store');
    Route::put('/campaigns/{campaign}/notes/{note}', [SessionNoteController::class, 'update'])->name('notes.update');
    Route::post('/campaigns/{campaign}/notes/{note}/pin', [SessionNoteController::class, 'togglePin'])->name('notes.togglePin');
    Route::delete('/campaigns/{campaign}/notes/{note}', [SessionNoteController::class, 'destroy'])->name('notes.destroy');
    Route::post('/campaigns/{campaign}/notes/{note}/restore', [SessionNoteController::class, 'restore'])->name('notes.restore');
});

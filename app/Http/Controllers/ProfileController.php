<?php

namespace App\Http\Controllers;

use App\Models\Campaign;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class ProfileController extends Controller
{
    /** Show the account page */
    public function edit(Request $request): View
    {
        return view('profile.edit', [
            'user' => $request->user(),
            'ownedCampaigns' => Campaign::where('owner_id', $request->user()->id)->orderBy('name')->get(),
        ]);
    }

    /** Change the password. Other sessions are closed by the AuthenticateSession middleware. */
    public function updatePassword(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'current_password' => ['required', 'string', 'current_password'],
            'password' => ['required', 'string', 'min:8', 'confirmed'],
        ]);

        $request->user()->forceFill([
            'password' => $validated['password'],
            'remember_token' => Str::random(60),
        ])->save();
        $request->session()->regenerate();

        return back()->with('success', 'Password aggiornata. Gli altri dispositivi dovranno accedere di nuovo.');
    }

    /** Permanently delete the account */
    public function destroy(Request $request): RedirectResponse
    {
        $request->validate(['delete_password' => ['required', 'string', 'current_password']]);
        $user = $request->user();

        // Owned campaigns are deleted in cascade with their owner, so other members would lose them unknowingly.
        if (Campaign::where('owner_id', $user->id)->exists()) {
            throw ValidationException::withMessages([
                'delete_password' => 'Prima di eliminare l\'account devi eliminare le campagne che hai creato.',
            ]);
        }

        Auth::logout();
        Password::deleteToken($user);
        $user->delete();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect()->route('login')->with('success', 'Il tuo account è stato eliminato.');
    }
}

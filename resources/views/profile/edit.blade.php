@extends('layouts.app')

@section('title', 'Il tuo account')

@section('content')
<div class="max-w-2xl mx-auto my-6 sm:my-10 space-y-6">
    <div>
        <h1 class="font-['Cinzel'] text-2xl sm:text-3xl font-bold text-white mb-1.5">Il tuo account</h1>
        <p class="text-sm text-slate-400">{{ $user->name }} · {{ $user->email }}</p>
    </div>

    <div class="glass-panel p-6 sm:p-8 rounded-2xl">
        <h2 class="font-['Cinzel'] text-xl font-bold text-white mb-4">Cambia password</h2>
        <form method="POST" action="{{ route('profile.updatePassword') }}" class="space-y-4">
            @csrf
            @method('PUT')
            <div>
                <label for="current_password" class="block text-xs font-semibold uppercase tracking-wider text-slate-300 mb-1.5">Password attuale</label>
                <input type="password" id="current_password" name="current_password" required autocomplete="current-password" class="input-premium" />
                @error('current_password')
                    <p class="mt-1 text-xs text-rose-400">{{ $message }}</p>
                @enderror
            </div>
            <div>
                <label for="password" class="block text-xs font-semibold uppercase tracking-wider text-slate-300 mb-1.5">Nuova password (almeno 8 caratteri)</label>
                <input type="password" id="password" name="password" required autocomplete="new-password" class="input-premium" />
                @error('password')
                    <p class="mt-1 text-xs text-rose-400">{{ $message }}</p>
                @enderror
            </div>
            <div>
                <label for="password_confirmation" class="block text-xs font-semibold uppercase tracking-wider text-slate-300 mb-1.5">Conferma nuova password</label>
                <input type="password" id="password_confirmation" name="password_confirmation" required autocomplete="new-password" class="input-premium" />
                @error('password_confirmation')
                    <p class="mt-1 text-xs text-rose-400">{{ $message }}</p>
                @enderror
            </div>
            <div class="flex justify-end">
                <button type="submit" class="btn-primary text-sm w-full sm:w-auto">
                    <x-icon-label icon="check" label="Aggiorna password" showOnMobile="true" />
                </button>
            </div>
        </form>
    </div>

    <div class="glass-panel p-6 sm:p-8 rounded-2xl border-rose-500/30">
        <h2 class="font-['Cinzel'] text-xl font-bold text-rose-300 mb-1.5">Elimina account</h2>
        @if($ownedCampaigns->isNotEmpty())
            <p class="text-sm text-slate-400 mb-3">Prima di eliminare l'account devi eliminare le campagne che hai creato:</p>
            <ul class="list-disc list-inside text-sm space-y-1">
                @foreach($ownedCampaigns as $campaign)
                    <li><a href="{{ route('campaigns.edit', $campaign) }}" class="text-amber-300 hover:text-amber-200">{{ $campaign->name }}</a></li>
                @endforeach
            </ul>
        @else
            <p class="text-sm text-slate-400 mb-4">L'operazione è irreversibile. Pagine, note e mappe che hai aggiunto alle campagne altrui resteranno al gruppo, senza il tuo nome.</p>
            <form method="POST" action="{{ route('profile.destroy') }}" onsubmit="return confirm('Eliminare definitivamente il tuo account?')" class="space-y-4">
                @csrf
                @method('DELETE')
                <div>
                    <label for="delete_password" class="block text-xs font-semibold uppercase tracking-wider text-slate-300 mb-1.5">Password</label>
                    <input type="password" id="delete_password" name="delete_password" required autocomplete="current-password" class="input-premium" />
                    @error('delete_password')
                        <p class="mt-1 text-xs text-rose-400">{{ $message }}</p>
                    @enderror
                </div>
                <div class="flex justify-end">
                    <button type="submit" class="btn-danger text-sm w-full sm:w-auto">
                        <x-icon-label icon="trash-2" label="Elimina account" showOnMobile="true" />
                    </button>
                </div>
            </form>
        @endif
    </div>
</div>
@endsection

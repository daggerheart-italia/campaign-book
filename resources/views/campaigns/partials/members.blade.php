<div class="space-y-6" x-data="{ 
    copyFeedback: '',
    copyToClipboard(text, label) {
        navigator.clipboard.writeText(text).then(() => {
            this.copyFeedback = label;
            setTimeout(() => { this.copyFeedback = ''; }, 2500);
        });
    }
}">

    <!-- Notification when link is copied -->
    <div x-show="copyFeedback" x-transition class="p-3 rounded-xl bg-amber-500/20 border border-amber-500/40 text-amber-200 text-xs font-semibold flex items-center gap-2" x-cloak>
        <x-app-icon name="check" class="w-4 h-4 text-amber-400" />
        <span x-text="'Copiato negli appunti: ' + copyFeedback"></span>
    </div>

    @if($isGm)
    <!-- Invites Section -->
    <div class="grid grid-cols-1 md:grid-cols-2 gap-4">
        <!-- Player Invite -->
        <div class="glass-panel p-5 rounded-2xl relative overflow-hidden">
            <div class="flex items-center gap-2.5 mb-2">
                <span class="w-2.5 h-2.5 rounded-full bg-indigo-400"></span>
                <h3 class="font-['Cinzel'] text-base font-bold text-white">Invito per Giocatori</h3>
            </div>
            <p class="text-xs text-slate-400 leading-relaxed mb-4">
                Condividi questo link con i giocatori. Potranno visualizzare il grimorio, inserire annotazioni e aggiornare schede.
            </p>

            <div class="space-y-2">
                <div class="flex items-center gap-2">
                    <input type="text" readonly value="{{ url('/join/' . $campaign->invite_code_player) }}" 
                           class="input-premium text-xs font-mono select-all bg-black/40">
                    <button @click="copyToClipboard('{{ url('/join/' . $campaign->invite_code_player) }}', 'Link Giocatore')" 
                            class="btn-secondary text-xs py-2 px-3 shrink-0">
                        <x-icon-label icon="copy-check" label="Copia link giocatore" />
                    </button>
                </div>
                <div class="text-[11px] text-slate-400 flex items-center justify-between">
                    <span>Codice rapido: <strong class="text-indigo-300 font-mono">{{ $campaign->invite_code_player }}</strong></span>
                </div>
            </div>
        </div>

        <!-- GM Invite -->
        <div class="glass-panel p-5 rounded-2xl relative overflow-hidden">
            <div class="flex items-center gap-2.5 mb-2">
                <span class="w-2.5 h-2.5 rounded-full bg-amber-400"></span>
                <h3 class="font-['Cinzel'] text-base font-bold text-white">Invito per Co-Game Master</h3>
            </div>
            <p class="text-xs text-slate-400 leading-relaxed mb-4">
                Condividi questo link con chi deve avere pieni privilegi di gestione, svuotamento del cestino e compattazione revisioni.
            </p>

            <div class="space-y-2">
                <div class="flex items-center gap-2">
                    <input type="text" readonly value="{{ url('/join/' . $campaign->invite_code_gm) }}" 
                           class="input-premium text-xs font-mono select-all bg-black/40">
                    <button @click="copyToClipboard('{{ url('/join/' . $campaign->invite_code_gm) }}', 'Link Game Master')" 
                            class="btn-secondary text-xs py-2 px-3 shrink-0">
                        <x-icon-label icon="copy-check" label="Copia link Game Master" />
                    </button>
                </div>
                <div class="text-[11px] text-slate-400 flex items-center justify-between">
                    <span>Codice rapido: <strong class="text-amber-300 font-mono">{{ $campaign->invite_code_gm }}</strong></span>
                </div>
            </div>
        </div>
    </div>
    <form method="POST" action="{{ route('campaigns.regenerateInvites', $campaign) }}" onsubmit="return confirm('Rigenerare i link di invito? Quelli già condivisi smetteranno di funzionare.')" class="flex flex-col sm:flex-row sm:items-center justify-between gap-3">
        @csrf
        <p class="text-xs text-slate-400">Rigenera i link per revocare quelli già condivisi. Succede in automatico quando rimuovi un membro.</p>
        <button type="submit" class="btn-secondary text-xs py-2 px-3 shrink-0">
            <x-icon-label icon="refresh-cw" label="Rigenera link di invito" showOnMobile="true" />
        </button>
    </form>
    @endif

    <!-- Members Roster -->
    <div class="glass-panel p-5 rounded-2xl">
        <h3 class="font-['Cinzel'] text-base font-bold text-white mb-4 flex items-center gap-2">
            <x-app-icon name="users" class="w-5 h-5 text-amber-400" />
            <span>Partecipanti alla Campagna ({{ $campaign->users->count() }})</span>
        </h3>

        <div class="divide-y divide-white/[0.06]">
            @foreach($campaign->users as $member)
                @php
                    $isMemberGm = ($member->pivot->role === 'gm' || $member->id === $campaign->owner_id);
                    $isOwner = ($member->id === $campaign->owner_id);
                @endphp
                <div class="py-3 sm:py-4 flex flex-col sm:flex-row sm:items-center justify-between gap-3">
                    <div class="flex items-center gap-3">
                        <div class="w-10 h-10 rounded-xl bg-gradient-to-br from-amber-500/20 to-purple-500/20 border border-white/10 flex items-center justify-center font-bold text-amber-300 text-sm shrink-0">
                            {{ mb_substr($member->name, 0, 2) }}
                        </div>
                        <div>
                            <div class="flex items-center gap-2">
                                <span class="text-sm font-semibold text-white">{{ $member->name }}</span>
                                @if($isOwner)
                                    <span class="text-[10px] px-2 py-0.5 rounded-full bg-amber-500/20 text-amber-300 font-bold border border-amber-500/30">Creatore</span>
                                @endif
                            </div>
                            @if($isGm)
                                <div class="text-xs text-slate-400">{{ $member->email }}</div>
                            @endif
                        </div>
                    </div>

                    <!-- Role & Management Controls -->
                    <div class="flex items-center gap-2 self-end sm:self-auto">
                        @if($isGm && !$isOwner)
                            <!-- Role change form -->
                            <form method="POST" action="{{ route('campaigns.updateMemberRole', [$campaign, $member->id]) }}" class="inline">
                                @csrf
                                <select name="role" onchange="this.form.submit()" class="input-premium text-xs py-1 px-2.5 w-auto">
                                    <option value="player" {{ $member->pivot->role === 'player' ? 'selected' : '' }}>Giocatore</option>
                                    <option value="gm" {{ $member->pivot->role === 'gm' ? 'selected' : '' }}>Game Master</option>
                                </select>
                            </form>

                            <!-- Remove member form -->
                            <form method="POST" action="{{ route('campaigns.removeMember', [$campaign, $member->id]) }}" onsubmit="return confirm('Rimuovere questo membro dalla campagna? I link di invito già condivisi smetteranno di funzionare.')" class="inline">
                                @csrf
                                @method('DELETE')
                                <button type="submit" class="p-1.5 sm:px-3 rounded-lg text-slate-400 hover:text-rose-400 hover:bg-rose-500/10">
                                    <x-icon-label icon="trash-2" label="Rimuovi membro" />
                                </button>
                            </form>
                        @else
                            <span class="inline-flex items-center gap-1.5 px-2.5 py-1 rounded-full text-xs font-semibold {{ $isMemberGm ? 'bg-amber-500/20 text-amber-300 border border-amber-500/30' : 'bg-indigo-500/20 text-indigo-300 border border-indigo-500/30' }}">
                                <span class="w-1.5 h-1.5 rounded-full {{ $isMemberGm ? 'bg-amber-400' : 'bg-indigo-400' }}"></span>
                                {{ $isMemberGm ? 'Game Master' : 'Giocatore' }}
                            </span>
                        @endif
                    </div>
                </div>
            @endforeach
        </div>

        @if($campaign->owner_id !== auth()->id())
            <form method="POST" action="{{ route('campaigns.leave', $campaign) }}" onsubmit="return confirm('Abbandonare questa campagna? Per rientrare servirà un nuovo invito.')" class="mt-4 pt-4 border-t border-white/[0.06] flex justify-end">
                @csrf
                <button type="submit" class="btn-danger text-xs py-2 px-3">
                    <x-icon-label icon="log-out" label="Abbandona campagna" showOnMobile="true" />
                </button>
            </form>
        @endif
    </div>

</div>

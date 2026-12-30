<?php

namespace App\Http\Controllers;

use App\Models\Campaign;
use App\Models\CampaignMap;
use App\Models\MapPin;
use App\Models\SessionNote;
use App\Models\WikiPage;
use App\Models\WikiPageRevision;
use App\Services\CampaignSyncService;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Response;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class CampaignController extends Controller
{
    /**
     * Display a listing of the user's campaigns.
     */
    public function index()
    {
        $user = Auth::user();

        $campaigns = Campaign::where('owner_id', $user->id)
            ->orWhereHas('users', fn ($q) => $q->where('users.id', $user->id))
            ->with(['owner', 'users'])
            ->withCount(['wikiPages', 'mapPins', 'sessionNotes', 'maps'])
            ->distinct()
            ->latest()
            ->get();

        return view('campaigns.index', compact('campaigns'));
    }

    /**
     * Show the form for creating a new campaign.
     */
    public function create()
    {
        return view('campaigns.create');
    }

    /**
     * Store a newly created campaign.
     */
    public function store(Request $request)
    {
        $validated = $request->validate([
            'name' => 'required|string|max:255',
            'description' => 'nullable|string|max:1000',
            'system' => 'nullable|string|max:100',
        ]);

        $campaign = Campaign::create([
            'name' => $validated['name'],
            'description' => $validated['description'] ?? null,
            'system' => $validated['system'] ?? 'Daggerheart',
            'owner_id' => Auth::id(),
        ]);

        // Attach creator as GM
        $campaign->users()->syncWithoutDetaching([
            Auth::id() => ['role' => 'gm'],
        ]);

        return redirect()->route('campaigns.show', $campaign)
            ->with('success', 'Campagna creata con successo! Sei il Game Master.');
    }

    /**
     * Show the form for editing campaign details.
     */
    public function edit(Campaign $campaign)
    {
        $this->authorize('updateDetails', $campaign);

        return view('campaigns.edit', compact('campaign'));
    }

    /**
     * Update campaign details.
     */
    public function update(Request $request, Campaign $campaign)
    {
        $this->authorize('updateDetails', $campaign);

        $validated = $request->validate([
            'name' => 'required|string|max:255',
            'description' => 'nullable|string|max:1000',
        ]);

        $campaign->update($validated);

        return redirect()->route('campaigns.show', $campaign)
            ->with('success', 'Campagna aggiornata con successo.');
    }

    /**
     * Set or clear the public read-only link slug.
     */
    public function updateSharing(Request $request, Campaign $campaign)
    {
        $this->authorize('updateDetails', $campaign);

        $request->merge(['public_slug' => Str::lower(trim((string) $request->input('public_slug'))) ?: null]);

        $baseSlug = $request->input('public_slug');

        try {
            $validated = $request->validate([
                'public_slug' => [
                    'nullable',
                    'string',
                    'min:3',
                    'max:60',
                    'regex:/^[a-z0-9]+(?:-[a-z0-9]+)*$/',
                    Rule::unique('campaigns', 'public_slug')->ignore($campaign->id),
                ],
            ], [
                'public_slug.regex' => 'Il link può contenere solo lettere minuscole, numeri e trattini.',
                'public_slug.unique' => 'Questo link è già in uso, scegline un altro.',
            ]);
        } catch (ValidationException $e) {
            $errors = $e->errors();

            if (isset($errors['public_slug'])) {
                $suggestions = [];
                $fallbackBase = $baseSlug && $baseSlug !== '' ? $baseSlug : Str::slug($campaign->name);

                if ($fallbackBase !== '') {
                    $suggestions = $this->suggestPublicSlugs($fallbackBase, $campaign->id, 3);
                }

                if (! empty($suggestions)) {
                    return back()
                        ->withErrors($errors)
                        ->withInput()
                        ->with('public_slug_suggestions', $suggestions);
                }
            }

            throw $e;
        }

        $campaign->update(['public_slug' => $validated['public_slug']]);

        return redirect()->route('campaigns.edit', $campaign)
            ->with('success', $campaign->isPublic() ? 'Link pubblico attivato.' : 'Link pubblico disattivato.');
    }

    /**
     * Generate plausible alternative public slugs.
     */
    private function suggestPublicSlugs(string $base, int $campaignId, int $count = 3): array
    {
        $base = Str::lower(trim($base));
        $base = preg_replace('/[^a-z0-9-]+/', '-', $base);
        $base = trim($base, '-');

        if ($base === '' || strlen($base) < 3) {
            $base = 'campagna';
        }

        $suggestions = [];
        $attempts = 0;

        for ($i = 2; $i <= 20 && count($suggestions) < $count && $attempts < 50; $i++, $attempts++) {
            $candidate = $base.'-'.$i;

            if (strlen($candidate) > 60) {
                $candidate = substr($base, 0, max(3, 60 - strlen((string) $i) - 1)).'-'.$i;
            }

            if (Campaign::where('public_slug', $candidate)->where('id', '!=', $campaignId)->doesntExist()) {
                $suggestions[] = $candidate;
            }
        }

        while (count($suggestions) < $count && $attempts < 100) {
            $candidate = $base.'-'.Str::lower(Str::random(4));
            $attempts++;

            if (strlen($candidate) > 60) {
                $candidate = substr($base, 0, max(3, 60 - 5)).'-'.Str::lower(Str::random(4));
            }

            if (Campaign::where('public_slug', $candidate)->where('id', '!=', $campaignId)->doesntExist()) {
                $suggestions[] = $candidate;
            }
        }

        return array_values(array_unique($suggestions));
    }

    /**
     * Display the specified campaign workspace with tabs.
     */
    public function show(Campaign $campaign, CampaignSyncService $sync)
    {
        $this->authorize('view', $campaign);

        $campaign->load([
            'owner',
            'users',
            'maps' => fn ($q) => $q->withCount('pins')->latest(),
            'wikiPages' => fn ($q) => $q->latest(),
            'mapPins' => fn ($q) => $q->where(fn ($pins) => $pins->whereNull('campaign_map_id')->orWhereHas('campaignMap'))->with(['wikiPage', 'campaignMap'])->latest(),
            'sessionNotes' => fn ($q) => $q->with('user')->orderBy('is_pinned', 'desc')->latest(),
        ]);

        // Determine active map: default map or first uploaded map
        $activeMap = $campaign->maps->firstWhere('is_default', true) ?? $campaign->maps->first();

        // If user is GM, also load deleted items for trash tab
        $isGm = $campaign->isGm(Auth::user());
        $trashedWikiPages = $isGm ? WikiPage::onlyTrashed()->where('campaign_id', $campaign->id)->get() : collect();
        $trashedMapPins = $isGm ? MapPin::onlyTrashed()->where('campaign_id', $campaign->id)->get() : collect();
        $trashedSessionNotes = $isGm ? SessionNote::onlyTrashed()->where('campaign_id', $campaign->id)->get() : collect();
        $trashedMaps = $isGm ? CampaignMap::onlyTrashed()->where('campaign_id', $campaign->id)->get() : collect();

        $wikiPages = $campaign->wikiPages
            ->sortBy(fn (WikiPage $page): string => mb_strtolower(($page->category ?: 'Generale')."\0".$page->title))
            ->values();
        $wikiPageTree = $this->buildWikiPageTree($wikiPages);
        $wikiPageItems = $wikiPages->map(fn (WikiPage $page): array => [
            'id' => $page->id,
            'parent_id' => $page->parent_id,
            'title' => $page->title,
            'slug' => $page->slug,
            'category' => $page->category ?: 'Generale',
            'excerpt' => Campaign::excerpt($page->content),
            'updated_at' => $page->updated_at?->toIso8601String(),
            'url' => route('wiki.show', [$campaign, $page]),
            'edit_url' => route('wiki.edit', [$campaign, $page]),
            'revisions_url' => route('wiki.revisions', [$campaign, $page]),
            'sync_version' => $page->sync_version,
        ])->all();

        $categories = $wikiPages->pluck('category')
            ->unique()
            ->filter()
            ->sortBy(fn (string $category): string => mb_strtolower($category))
            ->values();
        $notesSyncCursor = $sync->createCursor($campaign);
        $pinsSyncCursor = $sync->createCursor($campaign);
        $wikiSyncCursor = $sync->createCursor($campaign);
        $mapsSyncCursor = $sync->createCursor($campaign);
        $wikiSnapshotCursor = null;
        $initialNotes = $campaign->sessionNotes->map(fn (SessionNote $note): array => [
            'id' => $note->id,
            'title' => $note->title,
            'session_date' => $note->session_date?->toDateString(),
            'session_date_label' => $note->session_date?->format('d/m/Y') ?? $note->created_at->format('d/m/Y'),
            'is_pinned' => $note->is_pinned,
            'content' => $note->content,
            'content_html' => $campaign->renderMarkdown($note->content),
            'author_name' => $note->user?->name ?? 'Autore sconosciuto',
            'created_at' => $note->created_at?->toIso8601String(),
            'sync_version' => $note->sync_version,
        ])->all();

        return view('campaigns.show', compact(
            'campaign',
            'activeMap',
            'isGm',
            'trashedWikiPages',
            'trashedMapPins',
            'trashedSessionNotes',
            'trashedMaps',
            'categories',
            'wikiPages',
            'wikiPageItems',
            'wikiPageTree',
            'notesSyncCursor',
            'pinsSyncCursor',
            'wikiSyncCursor',
            'mapsSyncCursor',
            'wikiSnapshotCursor',
            'initialNotes'
        ));
    }

    /**
     * Unified sync/delta endpoint for a single campaign entity type.
     */
    public function syncDelta(Request $request, Campaign $campaign, CampaignSyncService $sync)
    {
        $this->authorize('view', $campaign);

        $validated = $request->validate([
            'entity_type' => ['required', Rule::in(['note', 'pin', 'wiki', 'map'])],
            'cursor' => ['nullable', 'string', 'max:4096'],
            'map_id' => ['nullable', 'integer', Rule::exists('campaign_maps', 'id')->where('campaign_id', $campaign->id)],
        ]);

        if ($validated['entity_type'] === 'pin' && ! isset($validated['map_id'])) {
            $validated['map_id'] = null;
        }

        return response()->json($sync->syncDelta(
            $campaign,
            $validated['entity_type'],
            $validated['cursor'] ?? null,
            $validated['map_id'] ?? null
        ));
    }

    private function buildWikiPageTree(Collection $pages): array
    {
        $pagesById = $pages->keyBy('id');
        $childrenByParent = $pages
            ->filter(fn (WikiPage $page): bool => $page->parent_id !== null && $pagesById->has($page->parent_id))
            ->groupBy('parent_id');
        $rootPages = $pages->filter(
            fn (WikiPage $page): bool => $page->parent_id === null || ! $pagesById->has($page->parent_id)
        );

        $buildTree = function (Collection $siblings) use (&$buildTree, $childrenByParent): array {
            return $siblings->map(fn (WikiPage $page): array => [
                'page_id' => $page->id,
                'children' => $buildTree($childrenByParent->get($page->id, collect())),
            ])->all();
        };

        return $buildTree($rootPages);
    }

    /**
     * Join campaign via invite code form.
     */
    public function join(Request $request)
    {
        $request->validate([
            'code' => 'required|string',
        ]);

        $code = trim($request->code);

        return $this->processJoin($code);
    }

    /**
     * Join campaign via direct invite link.
     */
    public function joinByCode(string $code)
    {
        return $this->processJoin($code);
    }

    protected function processJoin(string $code)
    {
        $campaign = Campaign::where('invite_code_player', $code)
            ->orWhere('invite_code_gm', $code)
            ->first();

        if (! $campaign) {
            return redirect()->route('landing')
                ->with('error', 'Codice di invito non valido o campagna non trovata.');
        }

        if (! Auth::check()) {
            session()->put('url.intended', route('campaigns.joinByCode', $code));

            return redirect()->route('login');
        }

        $user = Auth::user();

        if ($campaign->isMember($user)) {
            return redirect()->route('campaigns.show', $campaign)
                ->with('success', "Fai già parte di \"{$campaign->name}\": il tuo ruolo non è cambiato.");
        }

        $role = ($code === $campaign->invite_code_gm) ? 'gm' : 'player';

        $campaign->users()->syncWithoutDetaching([
            $user->id => ['role' => $role],
        ]);

        $roleLabel = ($role === 'gm') ? 'Game Master' : 'Giocatore';

        return redirect()->route('campaigns.show', $campaign)
            ->with('success', "Ti sei unito a \"{$campaign->name}\" con il ruolo di {$roleLabel}!");
    }

    /**
     * Update member role (GM only).
     */
    public function updateMemberRole(Request $request, Campaign $campaign, $userId)
    {
        $this->authorize('manageMembers', $campaign);

        $request->validate([
            'role' => 'required|in:gm,player',
        ]);

        if ((int) $userId === (int) $campaign->owner_id) {
            return back()->with('error', 'Il proprietario della campagna non può cambiare ruolo.');
        }

        $campaign->users()->updateExistingPivot($userId, [
            'role' => $request->role,
        ]);

        return back()->with('success', 'Ruolo del membro aggiornato.');
    }

    /**
     * Remove member from campaign (GM only).
     */
    public function removeMember(Campaign $campaign, $userId)
    {
        $this->authorize('manageMembers', $campaign);

        if ((int) $userId === (int) $campaign->owner_id) {
            return back()->with('error', 'Non puoi rimuovere il proprietario della campagna.');
        }

        DB::transaction(function () use ($campaign, $userId): void {
            if ($campaign->users()->detach($userId) > 0) {
                $campaign->regenerateInviteCodes();
            }
        });

        return back()->with('success', 'Membro rimosso dalla campagna. I link di invito sono stati rigenerati: quelli condivisi in precedenza non sono più validi.');
    }

    /**
     * Leave a campaign the current user does not own.
     */
    public function leave(Campaign $campaign)
    {
        $this->authorize('view', $campaign);

        if ($campaign->owner_id === Auth::id()) {
            return back()->with('error', 'Il proprietario non può abbandonare la propria campagna.');
        }

        $campaign->users()->detach(Auth::id());

        return redirect()->route('campaigns.index')
            ->with('success', "Hai abbandonato la campagna \"{$campaign->name}\".");
    }

    /**
     * Regenerate the invite codes, revoking the links already shared (GM only).
     */
    public function regenerateInvites(Campaign $campaign)
    {
        $this->authorize('manageMembers', $campaign);

        $campaign->regenerateInviteCodes();

        return back()->with('success', 'Link di invito rigenerati: quelli condivisi in precedenza non sono più validi.');
    }

    /**
     * Empty trash (GM only).
     */
    public function emptyTrash(Campaign $campaign)
    {
        $this->authorize('manageTrash', $campaign);

        $imagePaths = CampaignMap::onlyTrashed()->where('campaign_id', $campaign->id)->pluck('image_path');

        DB::transaction(function () use ($campaign): void {
            WikiPage::onlyTrashed()->where('campaign_id', $campaign->id)->forceDelete();
            MapPin::onlyTrashed()->where('campaign_id', $campaign->id)->forceDelete();
            SessionNote::onlyTrashed()->where('campaign_id', $campaign->id)->forceDelete();
            CampaignMap::onlyTrashed()->where('campaign_id', $campaign->id)->forceDelete();

            DB::table('campaign_sync_events')->where('campaign_id', $campaign->id)->delete();
            DB::table('campaigns')->where('id', $campaign->id)->update([
                'sync_generation' => DB::raw('sync_generation + 1'),
            ]);
        });

        $this->deleteUnusedMapImages($imagePaths);

        return back()->with('success', 'Cestino svuotato definitivamente.');
    }

    /**
     * Permanently delete the campaign with all its contents (owner only).
     */
    public function destroy(Request $request, Campaign $campaign)
    {
        $this->authorize('destroyCampaign', $campaign);

        $request->validate(
            ['confirm_name' => ['required', 'string', Rule::in([$campaign->name])]],
            ['confirm_name.*' => 'Per eliminare la campagna scrivi il suo nome esatto.']
        );

        $imagePaths = CampaignMap::withTrashed()->where('campaign_id', $campaign->id)->pluck('image_path');
        $campaign->forceDelete();
        $this->deleteUnusedMapImages($imagePaths);

        return redirect()->route('campaigns.index')
            ->with('success', "La campagna \"{$campaign->name}\" è stata eliminata definitivamente.");
    }

    /**
     * Delete the given map images from storage, except those still used by a map.
     *
     * @param  Collection<int, string>  $imagePaths
     */
    private function deleteUnusedMapImages(Collection $imagePaths): void
    {
        $pathsStillInUse = CampaignMap::withTrashed()->whereIn('image_path', $imagePaths)->pluck('image_path');

        Storage::disk('public')->delete(
            $imagePaths->diff($pathsStillInUse)->reject(fn (string $path): bool => Str::isUrl($path))->values()->all()
        );
    }

    /**
     * Compact revisions (GM only): keeps only the 2 most recent revisions per wiki page.
     */
    public function compactRevisions(Campaign $campaign)
    {
        $this->authorize('manageTrash', $campaign);

        $wikiPageIds = $campaign->wikiPages()->withTrashed()->pluck('id');

        $revisionIdsToDelete = [];
        foreach ($wikiPageIds as $pageId) {
            $ids = WikiPageRevision::where('wiki_page_id', $pageId)
                ->orderBy('created_at', 'desc')
                ->skip(2)
                ->take(500)
                ->pluck('id')
                ->all();

            if (! empty($ids)) {
                $revisionIdsToDelete = array_merge($revisionIdsToDelete, $ids);
            }
        }

        $deletedCount = 0;
        if (! empty($revisionIdsToDelete)) {
            $deletedCount = WikiPageRevision::whereIn('id', $revisionIdsToDelete)->delete();
        }

        return back()->with('success', "Revisioni compattate con successo. Eliminate {$deletedCount} revisioni storiche ridondanti.");
    }

    /**
     * Export entire campaign content as Markdown.
     */
    public function export(Campaign $campaign)
    {
        $this->authorize('view', $campaign);

        $campaign->load(['wikiPages', 'sessionNotes', 'mapPins.campaignMap', 'mapPins.wikiPage']);

        $md = '# '.$campaign->name."\n\n";
        $md .= '**Sistema:** '.$campaign->system."\n";
        $md .= '**Data Esportazione:** '.now()->format('d/m/Y H:i')."\n\n";

        if ($campaign->description) {
            $md .= "## Descrizione della Campagna\n\n";
            $md .= $campaign->description."\n\n---\n\n";
        }

        $md .= "# Wiki & Grimorio\n\n";
        $grouped = $campaign->wikiPages->groupBy('category');
        foreach ($grouped as $cat => $pages) {
            $md .= '## Categoria: '.$cat."\n\n";
            foreach ($pages as $page) {
                $md .= '### '.$page->title."\n\n";
                $md .= $page->content."\n\n";
                $md .= "---\n\n";
            }
        }

        $md .= "# Mappa & Punti d'Interesse Segnati\n\n";
        foreach ($campaign->mapPins as $pin) {
            $mapName = $pin->campaignMap ? " [Mappa: {$pin->campaignMap->title}]" : '';
            $md .= '- **'.$pin->title.'**'.$mapName." (X: {$pin->x}%, Y: {$pin->y}%)";
            if ($pin->description) {
                $md .= ' - '.$pin->description;
            }
            if ($pin->wikiPage) {
                $md .= " [Vedi Wiki: {$pin->wikiPage->title}]";
            }
            $md .= "\n";
        }
        $md .= "\n---\n\n";

        $md .= "# Diario di Sessione\n\n";
        foreach ($campaign->sessionNotes as $note) {
            $date = $note->session_date ? $note->session_date->format('d/m/Y') : $note->created_at->format('d/m/Y');
            $md .= '### '.$note->title." ({$date})\n\n";
            $md .= $note->content."\n\n";
        }

        $filename = Str::slug($campaign->name).'-export.md';

        return Response::make($md, 200, [
            'Content-Type' => 'text/markdown',
            'Content-Disposition' => 'attachment; filename="'.$filename.'"',
        ]);
    }
}

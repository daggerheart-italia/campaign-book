<?php

namespace App\Http\Controllers;

use App\Models\Campaign;
use App\Models\CampaignMap;
use App\Models\MapPin;
use App\Services\CampaignSyncService;
use App\Services\MapImageOptimizer;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

class CampaignMapController extends Controller
{
    public const MAX_IMAGE_BYTES = 50 * 1024 * 1024;

    public const MAX_CHUNK_BYTES = 1024 * 1024;

    /**
     * Receive a single chunk of a map image being uploaded.
     */
    public function storeChunk(Request $request, Campaign $campaign): JsonResponse
    {
        $this->authorize('update', $campaign);

        $maxChunks = (int) ceil(self::MAX_IMAGE_BYTES / self::MAX_CHUNK_BYTES);

        $validated = $request->validate([
            'upload_id' => 'required|uuid',
            'index' => 'required|integer|min:0|lt:'.$maxChunks,
            'chunk' => 'required|file|max:'.(int) (self::MAX_CHUNK_BYTES / 1024),
        ]);

        $chunk = $request->file('chunk');
        $this->ensureWithinStorageQuota($this->storedBytes() + $this->pendingBytes() + $chunk->getSize());

        Storage::disk('local')->putFileAs(
            $this->chunkDirectory($campaign, $validated['upload_id']),
            $chunk,
            (string) $validated['index'],
        );

        return response()->json(['success' => true]);
    }

    /**
     * Assemble the uploaded chunks and store the new custom campaign map image.
     */
    public function store(Request $request, Campaign $campaign, CampaignSyncService $sync, MapImageOptimizer $optimizer)
    {
        $this->authorize('update', $campaign);

        $validated = $request->validate([
            'title' => 'required|string|max:255',
            'upload_id' => 'required|uuid',
            'total_chunks' => 'required|integer|min:1|max:'.(int) ceil(self::MAX_IMAGE_BYTES / self::MAX_CHUNK_BYTES),
        ]);

        $directory = $this->chunkDirectory($campaign, $validated['upload_id']);
        $disk = Storage::disk('local');
        $assembledPath = $directory.'/assembled';

        try {
            $this->assembleChunks($directory, (int) $validated['total_chunks']);

            $file = new UploadedFile($disk->path($assembledPath), 'map', null, null, true);

            if ($file->getSize() > self::MAX_IMAGE_BYTES) {
                throw ValidationException::withMessages([
                    'image' => 'L\'immagine supera la dimensione massima consentita.',
                ]);
            }

            Validator::make(['image' => $file], [
                'image' => 'required|image|mimes:jpeg,png,jpg,webp,gif',
            ])->validate();

            $optimizedPath = $optimizer->optimize($file->getRealPath(), $disk->path($directory.'/optimized'));

            if ($optimizedPath !== null) {
                $file = new UploadedFile($optimizedPath, 'map', null, null, true);
            }

            $this->ensureWithinStorageQuota($this->storedBytes() + $file->getSize());

            $path = Storage::disk('public')->putFile('maps', $file);

            $dimensions = @getimagesize($file->getRealPath());
        } finally {
            $disk->deleteDirectory($directory);
        }

        $map = DB::transaction(function () use ($campaign, $validated, $path, $dimensions, $request, $sync): CampaignMap {
            $isFirst = ! $campaign->maps()->exists();

            $map = $campaign->maps()->create([
                'created_by' => $request->user()?->id ?? Auth::id(),
                'title' => $validated['title'],
                'image_path' => $path,
                'width' => $dimensions ? $dimensions[0] : null,
                'height' => $dimensions ? $dimensions[1] : null,
                'is_default' => $isFirst,
            ]);

            $sync->record($campaign, $map, $request->user());

            return $map;
        });

        $message = "Mappa \"{$map->title}\" caricata con successo!";

        if ($request->wantsJson()) {
            session()->flash('success', $message);

            return response()->json([
                'success' => true,
                'message' => $message,
                'map' => $map,
            ]);
        }

        return back()->with('success', $message);
    }

    /**
     * Size of the map images uploaded by the current user, trashed ones included.
     */
    private function storedBytes(): int
    {
        $disk = Storage::disk('public');

        return (int) CampaignMap::withTrashed()
            ->where('created_by', Auth::id())
            ->pluck('image_path')
            ->filter(fn (string $path): bool => $disk->exists($path))
            ->sum(fn (string $path): int => $disk->size($path));
    }

    /**
     * Size of the chunks of uploads the current user has not completed yet, in any campaign.
     */
    private function pendingBytes(): int
    {
        $chunks = glob(Storage::disk('local')->path('map-chunks/*/'.Auth::id().'/*/*')) ?: [];

        return (int) array_sum(array_map(filesize(...), $chunks));
    }

    private function ensureWithinStorageQuota(int $bytes): void
    {
        $quotaMb = (int) config('maps.storage_quota_mb');

        if ($bytes > $quotaMb * 1024 * 1024) {
            throw ValidationException::withMessages([
                'image' => "Hai raggiunto lo spazio massimo per le mappe ({$quotaMb} MB). Elimina una mappa e svuota il cestino per liberarne.",
            ]);
        }
    }

    private function chunkDirectory(Campaign $campaign, string $uploadId): string
    {
        return 'map-chunks/'.$campaign->id.'/'.Auth::id().'/'.$uploadId;
    }

    private function assembleChunks(string $directory, int $totalChunks): void
    {
        $disk = Storage::disk('local');
        $output = fopen($disk->path($directory.'/assembled'), 'wb');

        try {
            for ($index = 0; $index < $totalChunks; $index++) {
                $chunkPath = $directory.'/'.$index;

                if (! $disk->exists($chunkPath)) {
                    throw ValidationException::withMessages([
                        'image' => 'Caricamento incompleto: mancano dei frammenti del file.',
                    ]);
                }

                $input = fopen($disk->path($chunkPath), 'rb');
                stream_copy_to_stream($input, $output);
                fclose($input);
            }
        } finally {
            fclose($output);
        }
    }

    /**
     * Set a map as the default active map (GM only).
     */
    public function setDefault(Request $request, Campaign $campaign, CampaignMap $map, CampaignSyncService $sync)
    {
        $this->authorize('updateDetails', $campaign);
        abort_unless($map->campaign_id === $campaign->id, 404);

        DB::transaction(function () use ($campaign, $map, $request, $sync): void {
            $previousDefaults = $campaign->maps()->where('is_default', true)->where('id', '!=', $map->id)->get();
            foreach ($previousDefaults as $oldDefault) {
                $oldDefault->update(['is_default' => false, 'updated_by' => $request->user()?->id]);
                $sync->record($campaign, $oldDefault, $request->user());
            }

            $map->update(['is_default' => true, 'updated_by' => $request->user()?->id]);
            $sync->record($campaign, $map, $request->user());
        });

        return back()->with('success', "La mappa \"{$map->title}\" è ora la mappa principale.");
    }

    /**
     * Show a print-friendly view of a map with its pins.
     */
    public function print(Campaign $campaign, CampaignMap $map)
    {
        $this->authorize('view', $campaign);
        abort_unless($map->campaign_id === $campaign->id, 404);

        $pins = $map->pins()->orderBy('id')->get();

        return view('campaigns.maps.print', compact('campaign', 'map', 'pins'));
    }

    /**
     * Delete a map image (soft delete).
     */
    public function destroy(
        Request $request,
        Campaign $campaign,
        CampaignMap $map,
        CampaignSyncService $sync
    ): RedirectResponse {
        $this->authorize('delete', $campaign);
        abort_unless($map->campaign_id === $campaign->id, 404);

        DB::transaction(function () use ($request, $campaign, $map, $sync): void {
            $pins = $map->pins()->get();

            // The map goes first, so restore() can recognise the pins deleted along with it by their deleted_at.
            $map->delete();
            $pins->each(function (MapPin $pin) use ($request, $campaign, $sync): void {
                $previousMapId = $pin->campaign_map_id;
                $pin->delete();
                $sync->record($campaign, $pin, $request->user(), deleted: true, previousMapId: $previousMapId);
            });
            $sync->record($campaign, $map, $request->user(), deleted: true);
        });

        // If default was deleted, set next map as default
        if ($map->is_default) {
            $next = $campaign->maps()->first();
            if ($next) {
                DB::transaction(function () use ($campaign, $next, $request, $sync): void {
                    $next->update(['is_default' => true, 'updated_by' => $request->user()?->id]);
                    $sync->record($campaign, $next, $request->user());
                });
            }
        }

        return back()->with('success', 'Mappa rimossa con successo.');
    }

    /**
     * Restore a map from trash, together with the pins deleted along with it (GM only).
     */
    public function restore(
        Request $request,
        Campaign $campaign,
        int $mapId,
        CampaignSyncService $sync
    ): RedirectResponse {
        $this->authorize('restore', $campaign);
        $map = CampaignMap::onlyTrashed()->where('campaign_id', $campaign->id)->findOrFail($mapId);

        DB::transaction(function () use ($request, $campaign, $map, $sync): void {
            $pins = MapPin::onlyTrashed()
                ->where('campaign_map_id', $map->id)
                ->where('deleted_at', '>=', $map->deleted_at)
                ->get();

            $map->is_default = ! $campaign->maps()->where('is_default', true)->exists();
            $map->restore();
            $pins->each(function (MapPin $pin) use ($request, $campaign, $sync): void {
                $pin->restore();
                $sync->record($campaign, $pin, $request->user());
            });
            $sync->record($campaign, $map, $request->user());
        });

        return back()->with('success', 'Mappa ripristinata con i suoi segnaposto.');
    }

    /**
     * Snapshot for sync manager.
     */
    public function snapshot(Request $request, Campaign $campaign, CampaignSyncService $sync): JsonResponse
    {
        $this->authorize('view', $campaign);

        $validated = $request->validate([
            'cursor' => ['nullable', 'string', 'max:4096'],
        ]);

        return response()->json($sync->snapshot(
            $campaign,
            'map',
            $validated['cursor'] ?? null,
            null
        ));
    }
}

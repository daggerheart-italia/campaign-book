<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class PruneSyncEvents extends Command
{
    protected $signature = 'campaigns:prune-sync-events {--days=7 : Elimina gli eventi di sincronizzazione più vecchi di questo numero di giorni}';

    protected $description = 'Elimina gli eventi di sincronizzazione obsoleti e aggiorna sync_generation delle campagne coinvolte';

    public function handle(): int
    {
        $days = max(1, (int) $this->option('days'));
        $cutoff = now()->subDays($days);
        $prunedTotal = 0;

        $campaignIds = DB::table('campaign_sync_events')
            ->where('created_at', '<', $cutoff)
            ->distinct()
            ->pluck('campaign_id');

        foreach ($campaignIds as $campaignId) {
            $deleted = DB::transaction(function () use ($campaignId, $cutoff): int {
                $count = DB::table('campaign_sync_events')
                    ->where('campaign_id', $campaignId)
                    ->where('created_at', '<', $cutoff)
                    ->delete();

                if ($count > 0) {
                    DB::table('campaigns')
                        ->where('id', $campaignId)
                        ->update(['sync_generation' => DB::raw('sync_generation + 1')]);
                }

                return $count;
            });

            $prunedTotal += $deleted;
        }

        $this->info("Eventi di sincronizzazione eliminati: {$prunedTotal}");

        return self::SUCCESS;
    }
}

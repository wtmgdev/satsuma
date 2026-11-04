<?php

namespace App\Jobs;

use App\Models\Site;
use App\Services\CreditService;
use App\Services\WordPressClientService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Cache;
use Throwable;

/**
 * Apply every pending plugin/theme/core update on a site, sequentially —
 * components on the same site must never update in parallel. One pre-update
 * backup covers the whole batch.
 */
class UpdateAllPendingJob implements ShouldQueue
{
    use Queueable;

    public int $timeout = 1800;

    public function __construct(public Site $site) {}

    public function handle(WordPressClientService $client, CreditService $credits): void
    {
        if (!Cache::add("site:update:{$this->site->id}", 1, 1800)) {
            return;
        }

        try {
            $components = collect()
                ->merge($this->site->plugins()->where('update_available', true)->get()->map(fn ($p) => ['plugin', $p->slug]))
                ->merge($this->site->themes()->where('update_available', true)->get()->map(fn ($t) => ['theme', $t->slug]));

            if ($this->site->core_update_available) {
                $components->push(['core', null]);
            }

            if ($components->isEmpty()) {
                return;
            }

            $hasRecentBackup = $this->site->backups()
                ->where('status', 'stored')
                ->where('created_at', '>', now()->subDay())
                ->exists();

            if (!$hasRecentBackup) {
                $backup = $this->site->backups()->create(['status' => 'pending']);
                (new RunSiteBackupJob($this->site, $backup))->handle($client, $credits);

                if ($backup->fresh()->status !== 'stored') {
                    throw new \RuntimeException('Pre-update backup failed — updates aborted.');
                }
            }

            $results = [];
            foreach ($components as [$type, $slug]) {
                $result = $client->updateComponent($this->site, $type, $slug);
                $results[] = [
                    'type' => $type,
                    'slug' => $slug,
                    'success' => (bool) ($result['success'] ?? false),
                    'error' => $result['error'] ?? null,
                ];
            }

            Cache::put("site:update-result:{$this->site->id}", ['batch' => $results], 600);

            if (collect($results)->every(fn ($r) => !$r['success'])) {
                $credits->refund($this->site->organization, 'site_update', quantity: $components->count(), site: $this->site);
            }

            dispatch(new SyncSiteStatusJob($this->site));
        } catch (Throwable $e) {
            Cache::put("site:update-result:{$this->site->id}", ['error' => $e->getMessage()], 600);
            $credits->refund($this->site->organization, 'site_update', site: $this->site);

            throw $e;
        } finally {
            Cache::forget("site:update:{$this->site->id}");
        }
    }
}

<?php

namespace App\Jobs;

use App\Models\Site;
use App\Models\SiteBackup;
use App\Services\CreditService;
use App\Services\WordPressClientService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Cache;
use Throwable;

/**
 * Update one plugin/theme/core on a site via the agent's signed /update
 * endpoint. A pre-update backup is taken first so a bad update can be
 * restored manually.
 */
class UpdateSiteComponentJob implements ShouldQueue
{
    use Queueable;

    public int $timeout = 600;

    public function __construct(
        public Site $site,
        public string $type,
        public ?string $slug = null,
        public bool $preBackupDone = false,
    ) {}

    public function handle(WordPressClientService $client, CreditService $credits): void
    {
        if (!Cache::add("site:update:{$this->site->id}", 1, 600)) {
            return;
        }

        try {
            if (!$this->preBackupDone && !$this->hasRecentBackup()) {
                $backup = $this->site->backups()->create(['status' => 'pending']);
                (new RunSiteBackupJob($this->site, $backup))->handle($client, $credits);

                if ($backup->fresh()->status !== 'stored') {
                    throw new \RuntimeException('Pre-update backup failed — update aborted.');
                }
            }

            $result = $client->updateComponent($this->site, $this->type, $this->slug);

            if (!($result['success'] ?? false)) {
                throw new \RuntimeException($result['error'] ?? 'Update failed.');
            }

            Cache::put("site:update-result:{$this->site->id}", [
                'type' => $this->type,
                'slug' => $this->slug,
                'old' => $result['old_version'] ?? null,
                'new' => $result['new_version'] ?? null,
            ], 600);

            dispatch(new SyncSiteStatusJob($this->site));
        } catch (Throwable $e) {
            Cache::put("site:update-result:{$this->site->id}", [
                'type' => $this->type,
                'slug' => $this->slug,
                'error' => $e->getMessage(),
            ], 600);
            $credits->refund($this->site->organization, 'site_update', site: $this->site);

            throw $e;
        } finally {
            Cache::forget("site:update:{$this->site->id}");
        }
    }

    private function hasRecentBackup(): bool
    {
        return $this->site->backups()
            ->where('status', 'stored')
            ->where('created_at', '>', now()->subDay())
            ->exists();
    }
}

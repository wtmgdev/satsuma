<?php

namespace App\Jobs;

use App\Models\Site;
use App\Models\SiteBackup;
use App\Services\CreditService;
use App\Services\WordPressClientService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Throwable;

/**
 * Ask the agent to build a backup on the site, poll until done, pull the
 * zip into Satsuma storage, and prune old backups beyond the retention cap.
 */
class RunSiteBackupJob implements ShouldQueue
{
    use Queueable;

    public int $timeout = 600;

    private const int RETENTION = 5;

    public function __construct(
        public Site $site,
        public SiteBackup $backup,
    ) {}

    public function handle(WordPressClientService $client, CreditService $credits): void
    {
        if (!Cache::add("site:backup:{$this->site->id}", 1, 600)) {
            $this->backup->update(['status' => 'failed', 'error' => 'A backup is already running.']);

            return;
        }

        try {
            // Reuse the remote backup across retries — creating a new one each
            // attempt would pile up pending backups on the site.
            $remoteId = $this->backup->remote_id ?? $client->createBackup($this->site);

            if ($remoteId === null) {
                throw new \RuntimeException('The site did not accept the backup request.');
            }

            $this->backup->update(['remote_id' => $remoteId, 'status' => 'running']);

            $status = $this->poll($client, $remoteId);

            if (($status['status'] ?? null) !== 'done') {
                throw new \RuntimeException($status['error'] ?? 'The backup did not finish.');
            }

            $response = Http::timeout(300)->get($client->backupDownloadUrl($this->site, $remoteId));

            if (!$response->successful() || strlen($response->body()) === 0) {
                throw new \RuntimeException('Could not pull the backup from the site.');
            }

            $path = "backups/{$this->site->organization_id}/{$this->site->id}/{$remoteId}.zip";
            Storage::put($path, $response->body());

            $this->backup->update([
                'status' => 'stored',
                'path' => $path,
                'size' => $status['size'] ?? strlen($response->body()),
                'sha256' => $status['sha256'] ?? hash('sha256', $response->body()),
            ]);

            $this->prune();
        } catch (Throwable $e) {
            $this->backup->update(['status' => 'failed', 'error' => $e->getMessage()]);
            $credits->refund($this->site->organization, 'site_backup', site: $this->site);

            throw $e;
        } finally {
            Cache::forget("site:backup:{$this->site->id}");
        }
    }

    private function poll(WordPressClientService $client, string $remoteId): array
    {
        for ($i = 0; $i < 60; $i++) {
            $status = $client->backupStatus($this->site, $remoteId);

            if (in_array($status['status'] ?? null, ['done', 'failed'], true)) {
                return $status;
            }

            sleep(5);
        }

        return ['status' => 'timeout'];
    }

    private function prune(): void
    {
        $stored = $this->site->backups()
            ->where('status', 'stored')
            ->latest()
            ->pluck('id', 'path')
            ->skip(self::RETENTION);

        foreach ($stored as $path => $id) {
            Storage::delete($path);
            SiteBackup::destroy($id);
        }
    }
}

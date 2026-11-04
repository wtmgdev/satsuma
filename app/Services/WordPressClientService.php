<?php

namespace App\Services;

use App\ConnectionStatus;
use App\Models\Site;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

class WordPressClientService
{
    public function fetchSiteInventory(Site $site): array
    {
        try {
            $response = Http::baseUrl(rtrim($site->url, '/'))
                ->acceptJson()
                ->timeout(10)
                ->connectTimeout(5)
                ->withHeaders([
                    'X-Agent-Token' => $site->api_token,
                    'X-Satsuma-Url' => rtrim(config('app.url'), '/'),
                ])
                ->get('/wp-json/agent/v1/system-info');

            return $response->throw()->json() ?? [];
        } catch (ConnectionException|RequestException $e) {
            $site->update(['connection_status' => ConnectionStatus::Offline]);

            Log::warning('Site inventory fetch failed.', [
                'site_id' => $site->id,
                'url' => $site->url,
                'error' => $e->getMessage(),
            ]);

            return [];
        }
    }

    /**
     * Lightweight authenticated connection check. Returns a result array with
     * the agent payload on success, or a plain-language failure hint.
     */
    public function pingSite(Site $site): array
    {
        try {
            $response = Http::baseUrl(rtrim($site->url, '/'))
                ->acceptJson()
                ->timeout(5)
                ->connectTimeout(3)
                ->withHeaders([
                    'X-Agent-Token' => $site->api_token,
                    'X-Satsuma-Url' => rtrim(config('app.url'), '/'),
                ])
                ->get('/wp-json/agent/v1/ping');

            $payload = $response->throw()->json();

            if (is_array($payload) && ($payload['ok'] ?? false) === true) {
                return [
                    'ok' => true,
                    'wp_version' => is_string($payload['wp_version'] ?? null) ? $payload['wp_version'] : null,
                    'php_version' => is_string($payload['php_version'] ?? null) ? $payload['php_version'] : null,
                ];
            }

            return ['ok' => false, 'hint' => 'Agent responded unexpectedly.'];
        } catch (ConnectionException|RequestException $e) {
            $site->update(['connection_status' => ConnectionStatus::Offline]);

            $status = $e instanceof RequestException ? $e->response?->status() : null;

            $hint = match (true) {
                $status === 404 => 'Agent plugin is missing or outdated — update it to the latest version.',
                in_array($status, [401, 403]) => 'Token mismatch — re-check the token stored in the agent settings.',
                $status !== null => "Agent responded with HTTP {$status}.",
                default => 'Site unreachable (connection error).',
            };

            Log::warning('Site ping failed.', [
                'site_id' => $site->id,
                'url' => $site->url,
                'http_status' => $status,
                'hint' => $hint,
                'error' => $e->getMessage(),
            ]);

            return ['ok' => false, 'hint' => $hint];
        }
    }

    /**
     * Run a signed write action on the site: plugin/theme/core update via
     * the agent's /update endpoint.
     */
    public function updateComponent(Site $site, string $type, ?string $slug = null): array
    {
        $body = json_encode(array_filter(['type' => $type, 'slug' => $slug]));

        try {
            $response = $this->signedRequest($site, 'POST', '/wp-json/agent/v1/update', $body);

            return $response->throw()->json() ?? ['success' => false, 'error' => 'empty response'];
        } catch (ConnectionException|RequestException $e) {
            return ['success' => false, 'error' => $this->hint($site, $e)];
        }
    }

    /**
     * Ask the agent to create a backup (runs async on the site via WP-Cron).
     * Returns the backup id or null on failure.
     */
    public function createBackup(Site $site): ?string
    {
        try {
            $response = $this->signedRequest($site, 'POST', '/wp-json/agent/v1/backup', '{}');
            $payload = $response->throw()->json();

            return is_string($payload['backup_id'] ?? null) ? $payload['backup_id'] : null;
        } catch (ConnectionException|RequestException $e) {
            $this->hint($site, $e);

            return null;
        }
    }

    /**
     * Poll the status of a backup on the site.
     */
    public function backupStatus(Site $site, string $backupId): ?array
    {
        try {
            $response = $this->signedRequest($site, 'GET', "/wp-json/agent/v1/backup/{$backupId}", '');

            return $response->throw()->json();
        } catch (ConnectionException|RequestException) {
            return null;
        }
    }

    /**
     * Signed URL to pull a finished backup off the site (one-time token).
     */
    public function backupDownloadUrl(Site $site, string $backupId): string
    {
        $token = hash_hmac('sha256', "backup-download:{$backupId}", $site->api_token);

        return rtrim($site->url, '/')."/wp-json/agent/v1/backup/{$backupId}/download?token={$token}";
    }

    /**
     * Send an HMAC-signed request to the agent. The API token never travels:
     * the signature proves knowledge of it, the timestamp bounds the window
     * to ±5 minutes, and the nonce/action id make each request single-use.
     */
    private function signedRequest(Site $site, string $method, string $path, string $body)
    {
        $timestamp = (string) time();
        $nonce = (string) Str::uuid();
        $actionId = (string) Str::uuid();
        // The agent signs the REST route (/agent/v1/x), not the /wp-json URL.
        $route = '/'.ltrim(preg_replace('#^/wp-json#', '', parse_url($path, PHP_URL_PATH) ?? $path), '/');
        $signature = hash_hmac(
            'sha256',
            "{$timestamp}\n{$method}\n{$route}\n{$nonce}\n".hash('sha256', $body),
            $site->api_token,
        );

        return Http::baseUrl(rtrim($site->url, '/'))
            ->acceptJson()
            ->withBody($body, 'application/json')
            ->timeout(30)
            ->connectTimeout(10)
            ->withHeaders([
                'X-Agent-Timestamp' => $timestamp,
                'X-Agent-Nonce' => $nonce,
                'X-Agent-Signature' => $signature,
                'X-Agent-Action-Id' => $actionId,
                'X-Agent-Action-Token' => hash_hmac('sha256', $actionId, $site->api_token),
                'X-Satsuma-Url' => rtrim(config('app.url'), '/'),
            ])
            ->send($method, $path);
    }

    private function hint(Site $site, ConnectionException|RequestException $e): string
    {
        $site->update(['connection_status' => ConnectionStatus::Offline]);
        $status = $e instanceof RequestException ? $e->response?->status() : null;

        return match (true) {
            $status === 404 => 'Agent plugin is missing or outdated — update it to the latest version.',
            in_array($status, [401, 403]) => 'Token mismatch — re-check the token stored in the agent settings.',
            $status !== null => "Agent responded with HTTP {$status}.",
            default => 'Site unreachable (connection error).',
        };
    }
}
